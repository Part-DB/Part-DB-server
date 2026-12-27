<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\EventSubscriber;

use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\LoginFailureReason;
use App\Entity\UserSystem\ApiTokenType;
use App\Entity\UserSystem\User;
use App\EventSubscriber\LogSystem\LogLoginFailureSubscriber;
use App\Security\ApiTokenAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

#[Group('slow')]
#[Group('DB')]
final class LogLoginFailureSubscriberTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function login(string $username, string $password): void
    {
        $crawler = $this->client->request('GET', '/en/login');
        $this->client->submit($crawler->selectButton('submit')->form(['_username' => $username, '_password' => $password]));
        self::assertResponseRedirects();
    }

    private function unknownToken(): string
    {
        return ApiTokenType::PERSONAL_ACCESS_TOKEN->getTokenPrefix().bin2hex(random_bytes(32));
    }

    /**
     * @return LoginFailedLogEntry[]
     */
    private function entries(): array
    {
        return $this->em()->getRepository(LoginFailedLogEntry::class)->findBy([], ['id' => 'ASC']);
    }

    public function testWrongPassword(): void
    {
        $this->login('admin', 'wrong');

        $entries = $this->entries();
        self::assertCount(1, $entries);
        self::assertSame(LoginFailureReason::PASSWORD, $entries[0]->getReason());
        self::assertSame($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin'])->getID(), $entries[0]->getTargetID());
        self::assertSame('127.0.0.0', $entries[0]->getIPAddress());
        self::assertFalse($entries[0]->isLimitReached());
    }

    public function testUnknownUsernameIsNotSaved(): void
    {
        $this->login('MySecretPassword', 'wrong');

        $entries = $this->entries();
        self::assertCount(1, $entries);
        self::assertNull($entries[0]->getTargetID());
        $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM log WHERE id = ?', [$entries[0]->getID()]);
        self::assertStringNotContainsString('MySecretPassword', implode(' ', $row));
    }

    public function testDisabledUser(): void
    {
        $this->em()->getRepository(User::class)->findOneBy(['name' => 'user'])->setDisabled(true);
        $this->em()->flush();

        $this->login('user', 'test');

        self::assertSame([LoginFailureReason::ACCOUNT], array_map(static fn(LoginFailedLogEntry $entry) => $entry->getReason(), $this->entries()));
    }

    public function testSuccessfulLoginIsNotLogged(): void
    {
        $this->login('admin', 'test');

        self::assertSame([], $this->entries());
    }

    public function testInvalidApiToken(): void
    {
        $this->client->request('GET', '/api/parts', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->unknownToken()]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([LoginFailureReason::API_TOKEN], array_map(static fn(LoginFailedLogEntry $entry) => $entry->getReason(), $this->entries()));
    }

    public function testNumberOfEntriesIsLimited(): void
    {
        //The limits are reset between requests during the tests, so use the subscriber directly
        $subscriber = self::getContainer()->get(LogLoginFailureSubscriber::class);
        $fail = function (string $ip) use ($subscriber): void {
            $request = new Request(server: ['REMOTE_ADDR' => $ip]);
            $subscriber->onLoginFailure(new LoginFailureEvent(new BadCredentialsException(),
                self::createStub(AuthenticatorInterface::class), $request, null, 'main'));
        };

        for ($i = 0; $i < 25; $i++) {
            $fail('10.0.0.1');
        }
        $entries = $this->entries();
        self::assertCount(20, $entries);
        self::assertTrue($entries[19]->isLimitReached());
        self::assertFalse($entries[18]->isLimitReached());

        //Other addresses are still logged, until the limit for all of them is reached
        for ($i = 0; $i < 250; $i++) {
            $fail('10.0.1.'.$i);
        }
        $entries = $this->entries();
        self::assertCount(200, $entries);
        self::assertTrue($entries[199]->isLimitReached());
    }

    public function testExpectedFailuresAreNotLogged(): void
    {
        $subscriber = self::getContainer()->get(LogLoginFailureSubscriber::class);
        $subscriber->onLoginFailure(new LoginFailureEvent(new InvalidCsrfTokenException(),
            self::createStub(AuthenticatorInterface::class), new Request(), null, 'main'));
        //E.g. an expired API token
        $subscriber->onLoginFailure(new LoginFailureEvent(new CustomUserMessageAuthenticationException('Token expired'),
            self::getContainer()->get(ApiTokenAuthenticator::class), new Request(), null, 'api_token'));

        self::assertSame([], $this->entries());
    }

    public function testEntryIsShownInLog(): void
    {
        $this->login('admin', 'wrong');
        $id = $this->entries()[0]->getID();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $this->client->request('GET', "/en/log/$id/details");

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Wrong username or password');
    }
}
