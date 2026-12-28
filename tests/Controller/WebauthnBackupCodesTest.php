<?php

declare(strict_types=1);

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
namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use App\Tests\Helpers\VirtualAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests that users, whose only second factor is a security key, do not lose access to their account with the key.
 */
#[Group('slow')]
#[Group('DB')]
final class WebauthnBackupCodesTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects(false);
    }

    private function getUser(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
    }

    private function registerKey(string $name = 'Key'): void
    {
        $this->client->request('POST', '/en/webauthn/register/options');
        $response = (new VirtualAuthenticator())->create($this->client->getResponse()->getContent());
        $this->client->request('POST', '/en/webauthn/register', ['_auth_code' => $response, 'keyName' => $name]);
    }

    public function testCodesAreCreatedWithFirstKey(): void
    {
        $this->client->loginUser($this->getUser());
        $this->client->request('GET', '/en/user/settings');
        self::assertSelectorNotExists('#single-key-hint');

        $this->registerKey();
        self::assertResponseRedirects('/en/user/settings?backup_codes_created=1');
        $codes = $this->getUser()->getBackupCodes();
        self::assertNotEmpty($codes);

        $this->client->followRedirect();
        self::assertSelectorExists('#backup-codes-created a[href="/en/user/2fa_backup_codes"]');
        self::assertSelectorExists('#single-key-hint');

        //Another key must not change the existing codes
        $this->registerKey();
        self::assertResponseRedirects('/en/user/settings');
        self::assertSame($codes, $this->getUser()->getBackupCodes());
        $this->client->followRedirect();
        self::assertSelectorNotExists('#backup-codes-created');
        self::assertSelectorNotExists('#single-key-hint');
    }

    public function testLoginWithBackupCode(): void
    {
        $this->client->loginUser($this->getUser());
        $this->registerKey();
        $codes = array_values($this->getUser()->getBackupCodes());
        $this->client->getCookieJar()->clear();

        $crawler = $this->client->request('GET', '/en/login');
        $this->client->submit($crawler->selectButton('submit')->form(['_username' => 'admin', '_password' => 'test']));
        $crawler = $this->client->request('GET', '/en/2fa');
        self::assertResponseIsSuccessful();

        //A wrong code must show an error
        $this->client->submit($crawler->filter('#backup-code-form')->form(['_auth_code' => 'wrong']));
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('.alert-danger');

        $this->client->submit($crawler->filter('#backup-code-form')->form(['_auth_code' => $codes[0]]));
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();
        //Every code can only be used once
        self::assertNotContains($codes[0], $this->getUser()->getBackupCodes());
    }

    public function testCodesAreRemovedWithLastKey(): void
    {
        $this->client->loginUser($this->getUser());
        $this->registerKey();
        $this->registerKey();

        $keys = self::getContainer()->get(EntityManagerInterface::class)->getRepository(WebauthnKey::class)->findBy(['name' => 'Key']);
        self::assertCount(2, $keys);
        $ids = array_map(static fn (WebauthnKey $key): int => $key->getId(), $keys);

        foreach ($ids as $i => $id) {
            $crawler = $this->client->request('GET', '/en/user/settings');
            $token = $crawler->filter('#tfa-u2f input[name="_token"]')->first()->attr('value');
            $this->client->request('DELETE', '/en/user/u2f_delete', ['_token' => $token, 'webauthn_key_id' => $id]);
            self::assertResponseRedirects('/en/user/settings');
            self::assertSame($i === 1, $this->getUser()->getBackupCodes() === []);
        }
    }

    public function testCodesCanBeCreatedForExistingKey(): void
    {
        $this->client->loginUser($this->getUser());
        $this->registerKey();
        //Keys which were registered before Part-DB 3.0 have no backup codes
        $user = $this->getUser();
        $user->setBackupCodes([]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/en/user/settings');
        $this->client->submit($crawler->filter('button[name="backup_codes[reset_codes]"]')->form());
        self::assertResponseRedirects('/en/user/settings');

        $user = $this->getUser();
        self::assertNotEmpty($user->getBackupCodes());
        //This must not enable the other 2FA method
        self::assertFalse($user->isGoogleAuthenticatorEnabled());
    }

    public function testKeyCanBeRegisteredIfTheGroupEnforces2FA(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $this->getUser();
        $user->getGroup()->setEnforce2FA(true);
        $em->flush();
        $this->client->loginUser($user);

        $this->client->request('GET', '/en/');
        self::assertResponseRedirects('http://localhost/en/user/settings');
        $this->client->request('GET', '/en/webauthn/register');
        self::assertResponseIsSuccessful();

        $this->registerKey();
        self::assertCount(1, $this->getUser()->getWebauthnKeys());
        $this->client->request('GET', '/en/');
        self::assertResponseIsSuccessful();
    }

    public function testLongKeyNamesAreShortened(): void
    {
        $this->client->loginUser($this->getUser());
        $this->registerKey(str_repeat('ä', 300));

        self::assertSame(str_repeat('ä', 255), $this->getUser()->getWebauthnKeys()->first()->getName());
    }

    public function testInvalidResponsesShowAnError(): void
    {
        $this->client->loginUser($this->getUser());
        foreach ([[], ['_auth_code' => ''], ['_auth_code' => '[]'], ['_auth_code' => '{"id": 1, "response": "x"}']] as $data) {
            $this->client->request('POST', '/en/webauthn/register/options');
            $this->client->request('POST', '/en/webauthn/register', $data);
            self::assertResponseRedirects('/en/webauthn/register');
        }
        self::assertCount(0, $this->getUser()->getWebauthnKeys());
    }
}
