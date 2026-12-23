<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\User;
use App\Settings\LabelSystem\PrintAgentSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Plays both sides: the user in the browser, and the print agent with an API token.
 */
#[Group("slow")]
#[Group("DB")]
final class PrintJobControllerTest extends WebTestCase
{
    private const AGENT = '/remote-messenger/clients/3f6c1c1e-7f0e-4b43-9f0a-0d2f5a8f1b11';
    private const PART_PAGE = '/en/part/1';
    private const AGENT_PAGE = '/en/label/agent';
    private const JOB_ROW = '.card-body h5 + .table-responsive tbody tr';
    private const PRINT_BUTTON = 'button[formaction*="/print/"]';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->enablePrintJobs(true);
    }

    protected function tearDown(): void
    {
        $this->enablePrintJobs(false);
        parent::tearDown();
    }

    private function enablePrintJobs(bool $enabled): void
    {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(PrintAgentSettings::class);
        $settings->printJobsEnabled = $enabled;
        $settingsManager->save($settings);
    }

    private function login(string $name = 'admin'): void
    {
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => $name]);
        $this->client->loginUser($user);
    }

    private function getUserId(string $name): int
    {
        return self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => $name])->getID();
    }

    /**
     * Sends a request like a print agent does and returns the decoded answer.
     */
    private function agentRequest(string $method, string $path = '', array $body = [], ?string $token = APITokenFixtures::TOKEN_READONLY): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_REMOTE_MESSENGER_PROTOCOL' => '1'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, self::AGENT.$path, server: $server, content: json_encode((object) $body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function registerAgent(array $capabilities = ['print_labels'], array $printers = [['id' => 'ql810', 'name' => 'Brother QL-810W', 'media' => '29 mm', 'online' => true]]): void
    {
        $this->agentRequest('PUT', body: [
            'name' => 'Workshop Pi',
            'software' => ['name' => 'pdb-print', 'version' => '1.0'],
            'capabilities' => $capabilities,
            'metadata' => ['printers' => $printers],
        ]);
        self::assertResponseIsSuccessful();
    }

    /**
     * Clicks the print button of the label menu on a part's page.
     */
    private function printFromPartPage(): void
    {
        $crawler = $this->client->request('GET', self::PART_PAGE);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('.dropdown-menu '.self::PRINT_BUTTON)->first()->form());
    }

    public function testPrintFromLabelMenu(): void
    {
        $this->registerAgent();
        $this->login();
        $this->printFromPartPage();
        self::assertResponseRedirects(self::PART_PAGE);

        $messages = $this->agentRequest('POST', '/fetch')['messages'];
        self::assertCount(1, $messages);
        self::assertSame('print_labels', $messages[0]['type']);
        self::assertSame(['profile_id' => 1, 'element_type' => 'part', 'element_ids' => '1', 'sent_by' => $this->getUserId('admin'), 'printer' => null], $messages[0]['body']);
        self::assertSame(3600, strtotime($messages[0]['expires_at']) - strtotime($messages[0]['created_at']));

        //The body has all that the agent needs to get the label
        $body = $messages[0]['body'];
        $this->client->request('POST', '/api/labels/generate', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_READONLY,
        ], content: json_encode(['profileId' => $body['profile_id'], 'elementType' => $body['element_type'], 'elementIds' => $body['element_ids']], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $this->agentRequest('POST', '/messages/'.$messages[0]['id'].'/ack', ['result' => ['message' => '1 page(s) on 29 mm']]);
        self::assertResponseStatusCodeSame(204);

        $this->login();
        $this->client->request('GET', '/en/label/agent');
        self::assertSelectorTextContains('.card-body', 'Workshop Pi');
        self::assertSelectorTextContains('.card-body', 'Brother QL-810W');
        self::assertSelectorTextContains('.card-body', '1 page(s) on 29 mm');
    }

    public function testRejectedJobShowsReason(): void
    {
        $this->registerAgent();
        $this->login();
        $this->printFromPartPage();
        $id = $this->agentRequest('POST', '/fetch')['messages'][0]['id'];
        $this->agentRequest('POST', '/messages/'.$id.'/reject', ['reason' => 'The cover is <b>open</b>']);

        $this->login();
        $this->client->request('GET', '/en/label/agent');
        self::assertSelectorTextContains('.card-body', 'Not printed');
        self::assertSelectorTextContains('.card-body', 'The cover is <b>open</b>');
    }

    public function testChoosePrinterInLabelGenerator(): void
    {
        $this->registerAgent(printers: [['id' => 'ql810', 'name' => 'Brother QL-810W'], ['id' => 'zebra'], ['name' => 'without ID'], 'nonsense']);
        $this->login();
        $crawler = $this->client->request('GET', '/en/label/1/dialog?target_id=1,%202&generate=1');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter(self::PRINT_BUTTON)); //The agent's choice and two printers

        $this->client->submit($crawler->filter(self::PRINT_BUTTON.'[value="zebra"]')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $body = $this->agentRequest('POST', '/fetch')['messages'][0]['body'];
        self::assertSame('zebra', $body['printer']);
        self::assertSame('1,2', $body['element_ids']);
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function invalidJobs(): iterable
    {
        yield 'wrong CSRF token' => [['_token' => 'wrong'], 400];
        yield 'unknown printer' => [['printer' => 'unknown'], 400];
        yield 'no elements' => [['target_id' => ''], 400];
        yield 'missing elements' => [['target_id' => '99999'], 400];
        yield 'invalid IDs' => [['target_id' => 'abc'], 400];
        yield 'external redirect' => [['_redirect' => '//evil.example'], 303];
    }

    #[DataProvider('invalidJobs')]
    public function testInvalidJobs(array $changes, int $status): void
    {
        $this->registerAgent();
        $this->login();
        $button = $this->client->request('GET', self::PART_PAGE)->filter('.dropdown-menu '.self::PRINT_BUTTON)->first()->form();
        $this->client->request('POST', $button->getUri(), array_merge($button->getPhpValues(), $changes));

        self::assertResponseStatusCodeSame($status);
        self::assertStringNotContainsString('evil', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertCount($status === 303 ? 1 : 0, $this->agentRequest('POST', '/fetch')['messages']);
    }

    public function testAgentsOfOtherUsersAreHidden(): void
    {
        $this->registerAgent();
        $this->login();
        $button = $this->client->request('GET', self::PART_PAGE)->filter('.dropdown-menu '.self::PRINT_BUTTON)->first()->form();

        $this->login('user');
        $crawler = $this->client->request('GET', self::PART_PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::PRINT_BUTTON));

        $this->client->request('POST', $button->getUri(), $button->getPhpValues());
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->agentRequest('POST', '/fetch')['messages']);
    }

    public function testSharedAgent(): void
    {
        $this->registerAgent();
        $this->login();
        $this->printFromPartPage();
        $crawler = $this->client->request('GET', self::AGENT_PAGE);
        $this->client->submit($crawler->filter('form[action$="/share"] button')->form());
        self::assertResponseRedirects(self::AGENT_PAGE);

        //Another user can print on it, but not manage it
        $this->login('user');
        $this->printFromPartPage();
        self::assertResponseRedirects(self::PART_PAGE);
        $crawler = $this->client->request('GET', self::AGENT_PAGE);
        self::assertSelectorTextContains('.card-body', 'Shared by');
        self::assertCount(0, $crawler->filter('form[action$="/share"], form[action$="/remove"]'));

        //They see their own job only, the owner sees both
        self::assertCount(1, $crawler->filter(self::JOB_ROW));
        self::assertStringContainsString('Test User', $crawler->filter(self::JOB_ROW)->text());
        $this->login();
        $crawler = $this->client->request('GET', self::AGENT_PAGE);
        self::assertCount(2, $crawler->filter(self::JOB_ROW));
        self::assertStringContainsString('Test User', $crawler->filter(self::JOB_ROW)->first()->text());

        $senders = [];
        while (($messages = $this->agentRequest('POST', '/fetch')['messages']) !== []) {
            foreach ($messages as $message) {
                $senders[] = $message['body']['sent_by'];
                $this->agentRequest('POST', '/messages/'.$message['id'].'/ack');
            }
        }
        self::assertSame([$this->getUserId('admin'), $this->getUserId('user')], $senders);
    }

    public function testStopSharing(): void
    {
        $this->registerAgent();
        $this->login();
        $this->client->submit($this->client->request('GET', self::AGENT_PAGE)->filter('form[action$="/share"] button')->form());
        $this->login('user');
        $button = $this->client->request('GET', self::PART_PAGE)->filter('.dropdown-menu '.self::PRINT_BUTTON)->first()->form();

        $this->login();
        $this->client->submit($this->client->request('GET', self::AGENT_PAGE)->filter('form[action$="/share"] button')->form());

        $this->login('user');
        $this->client->request('POST', $button->getUri(), $button->getPhpValues());
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->client->request('GET', self::PART_PAGE)->filter(self::PRINT_BUTTON));
    }

    #[TestWith(['share'])]
    #[TestWith(['remove'])]
    public function testOnlyTheOwnerManagesASharedAgent(string $action): void
    {
        $this->registerAgent();
        $this->login();
        $this->client->submit($this->client->request('GET', self::AGENT_PAGE)->filter('form[action$="/share"] button')->form());
        $path = $this->client->request('GET', self::AGENT_PAGE)->filter('form[action$="/'.$action.'"]')->attr('action');

        $this->login('user');
        $token = $this->client->request('GET', self::PART_PAGE)->filter('.dropdown-menu input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', $path, ['_token' => $token, 'shared' => '0']);
        self::assertResponseStatusCodeSame(404);
        self::assertGreaterThan(0, $this->client->request('GET', self::PART_PAGE)->filter(self::PRINT_BUTTON)->count());
    }

    public function testClientsThatCanNotPrintAreNotOffered(): void
    {
        $this->registerAgent(['locate_bin']);
        $this->login();
        self::assertCount(0, $this->client->request('GET', self::PART_PAGE)->filter(self::PRINT_BUTTON));
    }

    public function testRemoveAgent(): void
    {
        $this->registerAgent();
        $this->login();
        $this->printFromPartPage();
        $crawler = $this->client->request('GET', '/en/label/agent');
        $this->client->submit($crawler->filter('form[action$="/remove"]')->form());
        self::assertResponseRedirects('/en/label/agent');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.card-body', 'No print agent has connected');
        $this->agentRequest('POST', '/fetch');
        self::assertResponseStatusCodeSame(404);
    }

    public function testEndpointsNeedAnApiToken(): void
    {
        $this->agentRequest('PUT', body: ['name' => 'x'], token: null);
        self::assertResponseStatusCodeSame(401);

        //A browser session is not enough
        $this->login();
        $this->agentRequest('PUT', body: ['name' => 'x'], token: null);
        self::assertResponseStatusCodeSame(401);

        $this->agentRequest('PUT', body: ['name' => 'x'], token: APITokenFixtures::TOKEN_EXPIRED);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Agents find out this way if Part-DB can send print jobs, without registering.
     */
    public function testEndpointsOnlyExistIfEnabled(): void
    {
        $this->agentRequest('GET');
        self::assertResponseStatusCodeSame(405);

        $this->enablePrintJobs(false);
        $this->agentRequest('GET');
        self::assertResponseStatusCodeSame(404);
        $this->agentRequest('PUT', body: ['name' => 'x']);
        self::assertResponseStatusCodeSame(404);

        $this->login();
        $this->client->request('GET', '/en/label/agent');
        self::assertResponseStatusCodeSame(404);
    }
}
