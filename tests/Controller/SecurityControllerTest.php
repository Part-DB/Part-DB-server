<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use App\Controller\SecurityController;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

#[Group('slow')]
#[Group('DB')]
final class SecurityControllerTest extends WebTestCase
{
    public function testTargetPathIsKeptAfterFailedLogin(): void
    {
        $client = static::createClient();
        $client->followRedirects(false);

        $crawler = $client->request('GET', '/en/login?_target_path=/en/part/1/info');
        $this->assertResponseIsSuccessful();
        $this->assertSame('/en/part/1/info', $crawler->filter('input[name="_target_path"]')->attr('value'));

        //Submit a wrong password
        $form = $crawler->selectButton('submit')->form([
            '_username' => 'admin',
            '_password' => 'wrong',
        ]);
        $client->submit($form);

        //We must land on the login page again, with the target path still present
        $this->assertResponseRedirects();
        $location = $client->getResponse()->headers->get('Location');
        $this->assertStringContainsString('/en/login?_target_path=/en/part/1/info', $location);

        $crawler = $client->request('GET', $location);
        $this->assertSame('/en/part/1/info', $crawler->filter('input[name="_target_path"]')->attr('value'));

        //Now login correctly, which should redirect to the target path
        $form = $crawler->selectButton('submit')->form([
            '_username' => 'admin',
            '_password' => 'test',
        ]);
        $client->submit($form);
        $this->assertResponseRedirects('/en/part/1/info');
    }

    public function testExternalTargetPathIsIgnored(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/en/login?_target_path=//evil.example.com/');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('input[name="_target_path"]'));
        $this->assertCount(0, $crawler->filter('input[name="_failure_path"]'));
    }

    public function testNavbarLoginLinkTargetsCurrentPage(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/en/part/1/info?foo=bar');
        $this->assertResponseIsSuccessful();

        //The link rendered in the navbar itself
        $this->assertLoginLinkTarget('/part/1/info?foo=bar', $crawler->filter('#navbar-frame #login-link')->attr('href'));

        //The turbo-stream inside the content frame, which replaces the navbar link on turbo navigation
        $stream = $crawler->filter('turbo-frame#content turbo-stream[target="login-link"]');
        $this->assertCount(1, $stream);
        $link = (new Crawler($stream->filter('template')->html()))->filter('#login-link');
        $this->assertLoginLinkTarget('/part/1/info?foo=bar', $link->attr('href'));
    }

    private function assertLoginLinkTarget(string $expectedTarget, ?string $href): void
    {
        $this->assertNotNull($href);
        $this->assertSame('/en/login', parse_url($href, PHP_URL_PATH));
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $this->assertSame($expectedTarget, $query['_target_path'] ?? null);
    }

    public function testNavbarLoginLinkHasNoTargetOnLoginPage(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/en/login');
        $this->assertSame('/en/login', $crawler->filter('#navbar-frame #login-link')->attr('href'));
    }

    public function testLogoutRequiresCsrfToken(): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);

        //E.g. a link or an image on another site
        $client->request('GET', '/en/logout');
        $this->assertResponseStatusCodeSame(403);
        //Otherwise the client would send the previous page as referer, which other sites can not do
        $client->getHistory()->clear();
        $client->request('POST', '/en/logout', ['_csrf_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->assertResponseStatusCodeSame(403);

        //The user is still logged in, and can use the button in the navbar
        $crawler = $client->request('GET', '/en/user/settings');
        $this->assertResponseIsSuccessful();
        //Without this attribute, the script for the double-submit protection is not loaded on pages without other forms, and
        //the token is rejected as soon as the user has submitted any other form
        $this->assertCount(1, $crawler->filter('#login-menu form[action="/en/logout"] input[name="_csrf_token"][data-controller="csrf-protection"]'));
        $client->submit($crawler->filter('#login-menu form[action="/en/logout"]')->form());
        $this->assertResponseRedirects();

        $crawler = $client->request('GET', '/en/');
        $this->assertCount(0, $crawler->filter('#login-menu form[action="/en/logout"]'));
        $this->assertCount(1, $crawler->filter('#navbar-frame #login-link'));
    }

    public function testPasswordCanBeResetWithManuallyEnteredToken(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        //The password reset is disabled in the test environment, as no mailer is configured
        $controller = static::getContainer()->get(SecurityController::class);
        (new \ReflectionProperty($controller, 'allow_email_pw_reset'))->setValue($controller, true);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setPwResetToken(static::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher(User::class)->hash('the-token'));
        $user->setPwResetExpires(new \DateTimeImmutable('+1 hour'));
        $em->flush();
        $id = $user->getID();

        //The values of a link must not be editable
        $crawler = $client->request('GET', '/en/pw_reset/new_pw/user/the-token');
        $this->assertCount(1, $crawler->filter('input[name="form[username]"][disabled]'));
        $this->assertCount(1, $crawler->filter('input[name="form[token]"][disabled]'));

        $crawler = $client->request('GET', '/en/pw_reset/new_pw');
        $passwords = ['form[new_password][first]' => 'new-password', 'form[new_password][second]' => 'new-password'];
        $client->submit($crawler->filter('form[name="form"]')->form($passwords));
        $this->assertResponseIsUnprocessable();

        $client->submit($crawler->filter('form[name="form"]')->form($passwords + ['form[username]' => 'user', 'form[token]' => 'the-token']));
        $this->assertResponseRedirects();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $this->assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)
            ->isPasswordValid($em->find(User::class, $id), 'new-password'));
    }
}
