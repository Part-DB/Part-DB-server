<?php

declare(strict_types=1);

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

namespace App\Tests\Security\TwoFactor;

use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Webauthn\TrustPath\EmptyTrustPath;

#[Group('slow')]
#[Group('DB')]
final class WebauthnKeyLastUseTwoFactorProviderTest extends WebTestCase
{
    private const GOOGLE = 'google';
    private const WEBAUTHN = 'webauthn_two_factor_provider';

    /**
     * Log in with the password of a user that has an authenticator app and a security key
     */
    private function loginUntilTwoFactorPage(): KernelBrowser
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = $entityManager->getRepository(User::class)->findOneBy(['name' => 'user']);
        $this->assertNotNull($user);
        $user->setGoogleAuthenticatorSecret('JBSWY3DPEHPK3PXP');

        $key = new WebauthnKey('credential-id', 'public-key', [], 'none', new EmptyTrustPath(), Uuid::v4(), 'public-key', (string) $user->getID(), 0);
        $key->setName('Test key');
        $key->setUser($user);
        $user->addWebauthnKey($key);
        $entityManager->persist($key);
        $entityManager->flush();

        $form = $client->request('GET', '/en/login')->selectButton('submit')->form([
            '_username' => 'user',
            '_password' => 'test',
        ]);
        $client->submit($form);
        $this->assertResponseRedirects();

        return $client;
    }

    /**
     * @return string[]
     */
    private function getProviderLinks(Crawler $crawler): array
    {
        return $crawler->filter('ul.nav-pills a')->extract(['href']);
    }

    public function testProviderLinksKeepTheirOrderAndAreNotPrefetched(): void
    {
        $client = $this->loginUntilTwoFactorPage();

        $google = $client->request('GET', '/en/2fa?preferProvider='.self::GOOGLE);
        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('='.self::GOOGLE, (string) $google->filter('ul.nav-pills a.active')->attr('href'));

        $webauthn = $client->request('GET', '/en/2fa?preferProvider='.self::WEBAUTHN);
        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('='.self::WEBAUTHN, (string) $webauthn->filter('ul.nav-pills a.active')->attr('href'));

        $this->assertCount(2, $this->getProviderLinks($google));
        $this->assertSame($this->getProviderLinks($google), $this->getProviderLinks($webauthn));

        //Opening a link switches the provider, so it must not happen on hover
        $this->assertCount(2, $webauthn->filter('ul.nav-pills a[data-turbo-prefetch="false"]'));
    }

    public static function invalidCodeProvider(): \Iterator
    {
        yield 'code of an authenticator app' => ['123456'];
        yield 'not JSON' => ['ABCDEF'];
        yield 'empty' => [''];
        yield 'JSON, but no credential' => ['{"id": "test"}'];
    }

    #[DataProvider('invalidCodeProvider')]
    public function testInvalidWebauthnCodeIsRejected(string $code): void
    {
        $client = $this->loginUntilTwoFactorPage();
        $crawler = $client->request('GET', '/en/2fa?preferProvider='.self::WEBAUTHN);
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[data-webauthn-tfa-action="authenticate"]')->form();
        $client->submit($form, ['_auth_code' => $code]);
        $this->assertResponseRedirects('/en/2fa');

        //The user is still not logged in and sees the error
        $crawler = $client->followRedirect();
        $this->assertCount(1, $crawler->filter('.alert-danger'));
    }
}
