<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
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

namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Impersonation must only work via POST requests carrying a valid CSRF token.
 */
#[Group('slow')]
#[Group('DB')]
final class ImpersonationTest extends WebTestCase
{
    private function loginAs(string $username): KernelBrowser
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => $username]);
        if ($user === null) {
            self::markTestSkipped("Fixture user '$username' not found.");
        }
        $client->loginUser($user);

        return $client;
    }

    private function getTargetUserId(): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        if ($target === null) {
            self::markTestSkipped("Fixture user 'user' not found.");
        }

        return $target->getID();
    }

    public function testGetRequestDoesNotImpersonate(): void
    {
        $client = $this->loginAs('admin');
        $client->request('GET', '/en/?_switch_user=user');

        $token = static::getContainer()->get('security.token_storage')->getToken();
        self::assertNotInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken::class, $token);
        self::assertSame('admin', $token->getUser()->getUserIdentifier());
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $client = $this->loginAs('admin');
        $client->request('POST', '/switch-user', ['_switch_user' => 'user']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testPostWithInvalidCsrfTokenIsRejected(): void
    {
        $client = $this->loginAs('admin');
        $client->request('POST', '/switch-user', ['_switch_user' => 'user', '_csrf_token' => 'invalid']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testImpersonationWithValidTokenAndExit(): void
    {
        $client = $this->loginAs('admin');
        $id = $this->getTargetUserId();

        // The form on the user admin page contains the CSRF token
        $crawler = $client->request('GET', '/en/user/'.$id.'/edit');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form#impersonate-form');
        self::assertCount(1, $form, 'Impersonation form must be rendered outside of the main form');
        self::assertSame('POST', strtoupper($form->attr('method')));

        $client->request('POST', $form->attr('action'), $this->extractFields($form));
        self::assertResponseRedirects();

        // Now we are impersonating the user
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $token = static::getContainer()->get('security.token_storage')->getToken();
        self::assertInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken::class, $token);
        self::assertSame('user', $token->getUser()->getUserIdentifier());

        // The exit form is a POST form with CSRF token too
        $crawler = $client->getCrawler();
        $exit = $crawler->filter('#login-menu form[action$="/switch-user"]');
        self::assertCount(1, $exit);

        $client->request('POST', $exit->attr('action'), $this->extractFields($exit));
        self::assertResponseRedirects();
        $client->followRedirect();

        $token = static::getContainer()->get('security.token_storage')->getToken();
        self::assertNotInstanceOf(\Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken::class, $token);
        self::assertSame('admin', $token->getUser()->getUserIdentifier());
    }

    /**
     * @return array<string, string>
     */
    private function extractFields(\Symfony\Component\DomCrawler\Crawler $form): array
    {
        $fields = [];
        foreach ($form->filter('input[type=hidden]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $fields;
    }
}
