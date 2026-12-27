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

use App\Entity\LogSystem\SecurityEventLogEntry;
use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use App\Events\SecurityEvents;
use App\Security\WebauthnLoginToken;
use App\Tests\Helpers\VirtualAuthenticator;
use App\Settings\SystemSettings\SecuritySettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\PublicKeyCredentialSource;
use Webauthn\TrustPath\EmptyTrustPath;

#[Group('slow')]
#[Group('DB')]
final class WebauthnPasswordlessTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects(false);
        $this->setAllowed(true);
    }

    private function setAllowed(bool $allowed): void
    {
        $manager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $manager->get(SecuritySettings::class);
        $settings->allowPasswordlessLogin = $allowed;
        $manager->save($settings);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function getUser(string $name = 'admin'): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    /**
     * Saves the key of the given authenticator in the database, without doing a registration
     */
    private function addKey(VirtualAuthenticator $authenticator, bool $passwordless, string $username = 'admin'): int
    {
        $user = $this->getUser($username);
        $authenticator->userHandle = (string) $user->getID();

        $key = WebauthnKey::fromRegistration(new PublicKeyCredentialSource(
            publicKeyCredentialId: $authenticator->credentialId,
            type: 'public-key',
            transports: [],
            attestationType: 'none',
            trustPath: new EmptyTrustPath(),
            aaguid: Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            credentialPublicKey: $authenticator->getPublicKey(),
            userHandle: $authenticator->userHandle,
            counter: 0,
        ));
        $key->setName('Virtual key')->setUser($user)->setPasswordlessLogin($passwordless);
        $this->em()->persist($key);
        $this->em()->flush();

        return $key->getId();
    }

    private function getOptions(string $url = '/en/webauthn/login/options', array $parameters = []): string
    {
        $this->client->request('POST', $url, $parameters);
        self::assertResponseIsSuccessful();

        return $this->client->getResponse()->getContent();
    }

    private function login(VirtualAuthenticator $authenticator, array $parameters = []): void
    {
        $response = $authenticator->get($this->getOptions());
        $this->client->request('POST', '/en/webauthn/login', ['_auth_code' => $response] + $parameters);
    }

    private function getToken(): ?TokenInterface
    {
        //The token storage is reset after a request, so load the token from the session by another request
        $this->client->request('GET', '/en/login');

        return self::getContainer()->get('security.untracked_token_storage')->getToken();
    }

    private function assertLoginFailed(string $message): void
    {
        self::assertResponseRedirects();
        self::assertStringEndsWith('/en/login', $this->client->getResponse()->headers->get('Location'));
        $this->client->request('GET', '/en/login');
        self::assertSelectorTextContains('.alert-danger', $message);
        self::assertNull(self::getContainer()->get('security.untracked_token_storage')->getToken());
    }

    public function testLogin(): void
    {
        $authenticator = new VirtualAuthenticator();
        $id = $this->addKey($authenticator, true);

        $options = json_decode($this->getOptions(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('required', $options['userVerification']);
        //The server must not tell anything about the existing keys
        self::assertEmpty($options['allowCredentials'] ?? []);

        $this->login($authenticator, ['_target_path' => '/en/part/1/info']);
        self::assertResponseRedirects('/en/part/1/info');

        //The user has a 2FA method, but the login must be complete already
        $token = $this->getToken();
        self::assertInstanceOf(WebauthnLoginToken::class, $token);
        self::assertSame('admin', $token->getUserIdentifier());
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();

        $key = $this->em()->find(WebauthnKey::class, $id);
        self::assertNotNull($key->getLastTimeUsed());
        self::assertSame(1, $key->counter);
    }

    public function testPasswordLoginStillNeedsSecondFactor(): void
    {
        $this->addKey(new VirtualAuthenticator(), true);

        $crawler = $this->client->request('GET', '/en/login');
        $this->client->submit($crawler->selectButton('submit')->form(['_username' => 'admin', '_password' => 'test']));
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseRedirects();
        self::assertStringContainsString('/2fa', $this->client->getResponse()->headers->get('Location'));
    }

    public function testSecondFactorKeyIsRejected(): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, false);

        $this->login($authenticator);
        $this->assertLoginFailed('only be used as second factor');
    }

    public static function invalidAuthenticatorProvider(): \Generator
    {
        yield 'user not verified' => [static function (VirtualAuthenticator $a): void { $a->userVerified = false; }];
        yield 'handle of another user' => [static function (VirtualAuthenticator $a): void { $a->userHandle = '1'; }];
        yield 'no user handle' => [static function (VirtualAuthenticator $a): void { $a->userHandle = ''; }];
        yield 'unknown key' => [static function (VirtualAuthenticator $a): void { $a->credentialId = 'unknown'; }];
        yield 'other domain' => [static function (VirtualAuthenticator $a): void { $a->origin = 'https://evil.example'; }];
        yield 'subdomain' => [static function (VirtualAuthenticator $a): void { $a->origin = 'https://evil.localhost'; }];
        yield 'other relying party' => [static function (VirtualAuthenticator $a): void { $a->rpId = 'evil.example'; }];
    }

    #[DataProvider('invalidAuthenticatorProvider')]
    public function testInvalidResponseIsRejected(\Closure $modify): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, true);
        $modify($authenticator);

        $this->login($authenticator);
        $this->assertLoginFailed('failed');
    }

    public function testWrongPrivateKeyIsRejected(): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, true);

        $this->login(new VirtualAuthenticator($authenticator->credentialId, $authenticator->userHandle));
        $this->assertLoginFailed('failed');
    }

    public function testKeyWithSameIdOfOtherUserDoesNotInterfere(): void
    {
        $authenticator = new VirtualAuthenticator();
        //Another user registered a key with the same ID before
        $this->addKey(new VirtualAuthenticator($authenticator->credentialId), true, 'user');
        $this->addKey($authenticator, true);

        $this->login($authenticator);
        self::assertSame('admin', $this->getToken()?->getUserIdentifier());
    }

    public function testChallengeCanOnlyBeUsedOnce(): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, true);

        $options = $this->getOptions();
        $this->client->request('POST', '/en/webauthn/login', ['_auth_code' => 'invalid']);
        $this->assertLoginFailed('failed');

        $this->client->request('POST', '/en/webauthn/login', ['_auth_code' => $authenticator->get($options)]);
        $this->assertLoginFailed('failed');
    }

    public function testDisabledUserIsRejected(): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, true);
        $this->getUser()->setDisabled(true);
        $this->em()->flush();

        $this->login($authenticator);
        $this->assertLoginFailed('disabled');
    }

    public function testSamlUserIsRejected(): void
    {
        $authenticator = new VirtualAuthenticator();
        $this->addKey($authenticator, true);
        $this->getUser()->setSamlUser(true);
        $this->em()->flush();

        $this->login($authenticator);
        $this->assertLoginFailed('SSO');
    }

    private function register(VirtualAuthenticator $authenticator, bool $passwordless, array $parameters = []): void
    {
        $options = $this->getOptions('/en/webauthn/register/options', $passwordless ? ['passwordless' => '1'] : []);
        $this->client->request('POST', '/en/webauthn/register',
            ['_auth_code' => $authenticator->create($options), 'keyName' => 'New key'] + $parameters);
    }

    private function findNewKey(): ?WebauthnKey
    {
        return $this->em()->getRepository(WebauthnKey::class)->findOneBy(['name' => 'New key']);
    }

    public function testRegisterPasswordlessKey(): void
    {
        $this->client->loginUser($this->getUser());
        $authenticator = new VirtualAuthenticator();
        $this->register($authenticator, true);
        self::assertResponseRedirects('/en/user/settings?backup_codes_created=1');
        self::assertTrue($this->findNewKey()?->isPasswordlessLogin());
        $this->assertLastSecurityEvent(SecurityEvents::PASSWORDLESS_ENABLED);

        $this->client->request('GET', '/en/user/settings');
        self::assertSelectorExists('button[form="webauthn-passwordless-disable"]');
        self::assertSelectorNotExists('#webauthn-passwordless-enable');

        $this->client->getCookieJar()->clear();
        $this->login($authenticator);
        self::assertSame('admin', $this->getToken()?->getUserIdentifier());
    }

    public function testRegisterPasswordlessKeyNeedsUserVerification(): void
    {
        $this->client->loginUser($this->getUser());
        $this->register(new VirtualAuthenticator(userVerified: false), true);
        self::assertResponseRedirects('/en/webauthn/register');
        self::assertNull($this->findNewKey());
    }

    public function testRegisterSecondFactorKey(): void
    {
        $this->client->loginUser($this->getUser());
        $this->client->request('GET', '/en/webauthn/register');
        self::assertResponseIsSuccessful();

        //The checked options decide whether the key is passwordless, not the submitted data
        $this->register(new VirtualAuthenticator(userVerified: false), false, ['passwordless' => '1']);
        self::assertFalse($this->findNewKey()?->isPasswordlessLogin());
    }

    private function getSettingsCsrfToken(string $form): string
    {
        $crawler = $this->client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();

        return $crawler->filter($form.' input[name="_token"]')->attr('value');
    }

    public function testEnableAndDisableForExistingKey(): void
    {
        $authenticator = new VirtualAuthenticator();
        $id = $this->addKey($authenticator, false);
        $this->client->loginUser($this->getUser());

        $token = $this->getSettingsCsrfToken('#webauthn-passwordless-enable');

        //Without user verification it must not be possible
        $authenticator->userVerified = false;
        $this->client->request('POST', '/en/webauthn/passwordless/enable', ['_token' => $token, '_auth_code' => $authenticator->get($this->getOptions())]);
        self::assertResponseRedirects('/en/user/settings');
        self::assertFalse($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());

        //Nor without a valid CSRF token
        $authenticator->userVerified = true;
        $this->client->request('POST', '/en/webauthn/passwordless/enable', ['_auth_code' => $authenticator->get($this->getOptions())]);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());

        $this->client->request('POST', '/en/webauthn/passwordless/enable', ['_token' => $token, '_auth_code' => $authenticator->get($this->getOptions())]);
        self::assertResponseRedirects('/en/user/settings');
        self::assertTrue($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());
        $this->assertLastSecurityEvent(SecurityEvents::PASSWORDLESS_ENABLED);

        $token = $this->getSettingsCsrfToken('#webauthn-passwordless-disable');
        foreach ([[], ['_token' => 'invalid']] as $invalid_token) {
            $this->client->request('POST', '/en/webauthn/passwordless/disable', $invalid_token + ['key_id' => $id]);
            self::assertResponseStatusCodeSame(403);
            self::assertTrue($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());
        }

        $this->client->request('POST', '/en/webauthn/passwordless/disable', ['_token' => $token, 'key_id' => $id]);
        self::assertResponseRedirects('/en/user/settings');
        self::assertFalse($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());
        $this->assertLastSecurityEvent(SecurityEvents::PASSWORDLESS_DISABLED);
    }

    public function testKeysOfOtherUsersCanNotBeChanged(): void
    {
        $enabled = new VirtualAuthenticator();
        $enabled_id = $this->addKey($enabled, true, 'user');
        $disabled = new VirtualAuthenticator();
        $disabled_id = $this->addKey($disabled, false, 'user');
        $this->addKey(new VirtualAuthenticator(), false);

        $this->client->loginUser($this->getUser());
        $token = $this->getSettingsCsrfToken('#webauthn-passwordless-enable');

        $this->client->request('POST', '/en/webauthn/passwordless/enable', ['_token' => $token, '_auth_code' => $disabled->get($this->getOptions())]);
        $this->client->request('POST', '/en/webauthn/passwordless/disable', ['_token' => $token, 'key_id' => $enabled_id]);

        self::assertFalse($this->em()->find(WebauthnKey::class, $disabled_id)->isPasswordlessLogin());
        self::assertTrue($this->em()->find(WebauthnKey::class, $enabled_id)->isPasswordlessLogin());
    }

    public function testChangesNeedLogin(): void
    {
        foreach (['register/options', 'passwordless/enable', 'passwordless/disable'] as $path) {
            $this->client->request('POST', '/en/webauthn/'.$path);
            self::assertResponseStatusCodeSame(401);
        }
    }

    public function testNotAllowedByDefault(): void
    {
        self::assertFalse((new \ReflectionClass(SecuritySettings::class))->getDefaultProperties()['allowPasswordlessLogin']);
    }

    public function testLoginIsRejectedIfNotAllowed(): void
    {
        $authenticator = new VirtualAuthenticator();
        $id = $this->addKey($authenticator, true);

        //Even a challenge, which was requested when it still was allowed, must not be usable
        $response = $authenticator->get($this->getOptions());
        $this->setAllowed(false);
        $this->client->request('POST', '/en/webauthn/login', ['_auth_code' => $response]);
        $this->assertLoginFailed('not allowed on this instance');
        self::assertSelectorNotExists('#webauthn-login-btn');

        $this->client->request('POST', '/en/webauthn/login/options');
        self::assertFalse($this->client->getResponse()->isSuccessful());

        //The key keeps its setting, so that it works again after it was allowed again
        self::assertTrue($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());
        $this->setAllowed(true);
        $this->login($authenticator);
        self::assertSame('admin', $this->getToken()?->getUserIdentifier());
    }

    public function testKeysCanNotBeEnabledIfNotAllowed(): void
    {
        $authenticator = new VirtualAuthenticator();
        $id = $this->addKey($authenticator, false);
        $enabled_id = $this->addKey(new VirtualAuthenticator(), true);
        $this->client->loginUser($this->getUser());
        $token = $this->getSettingsCsrfToken('#webauthn-passwordless-enable');
        $response = $authenticator->get($this->getOptions());
        $new = new VirtualAuthenticator();
        $registration = $new->create($this->getOptions('/en/webauthn/register/options', ['passwordless' => '1']));

        $this->setAllowed(false);

        $this->client->request('POST', '/en/webauthn/passwordless/enable', ['_token' => $token, '_auth_code' => $response]);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->em()->find(WebauthnKey::class, $id)->isPasswordlessLogin());

        $this->client->request('POST', '/en/webauthn/register/options', ['passwordless' => '1']);
        self::assertResponseStatusCodeSame(403);

        //A registration which was started before results in a normal second factor key
        $this->client->request('POST', '/en/webauthn/register', ['_auth_code' => $registration, 'keyName' => 'New key']);
        self::assertFalse($this->findNewKey()?->isPasswordlessLogin());

        $this->client->request('GET', '/en/webauthn/register');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#passwordless');

        //Disabling must still be possible
        $token = $this->getSettingsCsrfToken('#webauthn-passwordless-disable');
        self::assertSelectorNotExists('#webauthn-passwordless-enable');
        $this->client->request('POST', '/en/webauthn/passwordless/disable', ['_token' => $token, 'key_id' => $enabled_id]);
        self::assertFalse($this->em()->find(WebauthnKey::class, $enabled_id)->isPasswordlessLogin());
    }

    public function testNormalKeyCanBeRegisteredIfNotAllowed(): void
    {
        $this->setAllowed(false);
        $this->client->loginUser($this->getUser());
        $this->register(new VirtualAuthenticator(), false);
        self::assertFalse($this->findNewKey()?->isPasswordlessLogin());
    }

    private function assertLastSecurityEvent(string $type): void
    {
        $entry = $this->em()->getRepository(SecurityEventLogEntry::class)->findOneBy([], ['id' => 'DESC']);
        self::assertSame($type, $entry?->getEventType());
    }
}
