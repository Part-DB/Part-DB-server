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


namespace App\Tests\Security;

use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\LoginFailureReason;
use App\Entity\UserSystem\Group as UserGroup;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Logs in via OpenID Connect with a mocked identity provider.
 */
#[Group('slow')]
#[Group('DB')]
final class OidcLoginTest extends WebTestCase
{
    private array $envBackup;
    private array $serverBackup;

    private string $issuer;
    private \OpenSSLAsymmetricKey $key;
    private KernelBrowser $client;
    /** @var array<string, int> The IDs of the groups by their name, as they differ between the databases */
    private array $groupIds = [];

    private string $nonce = '';
    private array $claims = [];
    /** @var array<string, mixed> Claims which are only contained in the ID token */
    private array $idTokenClaims = [];
    private ?string $userInfoSubject = 'subject';
    private ?int $authTime = null;
    private int $clockOffset = 0;
    private ?string $loginUrl = null;

    protected function setUp(): void
    {
        [$this->envBackup, $this->serverBackup] = [$_ENV, $_SERVER];

        //The metadata of the provider is cached, so use a new one for each test
        $this->issuer = 'https://'.bin2hex(random_bytes(8)).'.idp.test';
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        self::bootKernel();
        foreach ($this->em()->getRepository(UserGroup::class)->findAll() as $group) {
            $this->groupIds[$group->getName()] = $group->getID();
        }

        $this->boot(['OIDC_ENABLED' => '1']);
    }

    protected function tearDown(): void
    {
        [$_ENV, $_SERVER] = [$this->envBackup, $this->serverBackup];
        parent::tearDown();
    }

    private function boot(array $env): void
    {
        self::ensureKernelShutdown();
        foreach ($env + [
            'OIDC_ISSUER' => $this->issuer,
            'OIDC_CLIENT_ID' => 'partdb',
            'OIDC_CLIENT_SECRET' => 'secret',
            'OIDC_ROLE_MAPPING' => json_encode(['admin' => $this->groupIds['admins'], '*' => $this->groupIds['readonly']], JSON_THROW_ON_ERROR),
        ] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        $this->client = static::createClient();
        //Otherwise the mocked HTTP client would be lost after the first request
        $this->client->disableReboot();
        self::getContainer()->set('http_client', new MockHttpClient($this->respond(...)));
    }

    private function respond(string $method, string $url, array $options): JsonMockResponse
    {
        return new JsonMockResponse(match (substr($url, strlen($this->issuer))) {
            '/.well-known/openid-configuration' => [
                'issuer' => $this->issuer,
                'authorization_endpoint' => ($this->loginUrl ?? $this->issuer).'/auth',
                'token_endpoint' => $this->issuer.'/token',
                'userinfo_endpoint' => $this->issuer.'/userinfo',
                'jwks_uri' => $this->issuer.'/jwks',
                'end_session_endpoint' => $this->issuer.'/logout',
            ],
            //Like Entra ID, do not specify the optional "alg" of the key
            '/jwks' => ['keys' => [[
                'kty' => 'RSA', 'use' => 'sig', 'kid' => 'test',
                'n' => self::base64Url(openssl_pkey_get_details($this->key)['rsa']['n']),
                'e' => self::base64Url(openssl_pkey_get_details($this->key)['rsa']['e']),
            ]]],
            '/token' => ['access_token' => 'access', 'token_type' => 'Bearer', 'expires_in' => 300, 'id_token' => $this->idToken()],
            '/userinfo' => array_filter(['sub' => $this->userInfoSubject]) + $this->claims,
        });
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function idToken(): string
    {
        $payload = ['iss' => $this->issuer, 'sub' => 'subject', 'aud' => 'partdb', 'iat' => time() + $this->clockOffset, 'exp' => time() + 300, 'nonce' => $this->nonce] + $this->idTokenClaims;
        if ($this->authTime !== null) {
            $payload['auth_time'] = $this->authTime;
        }

        $data = self::base64Url(json_encode(['alg' => 'RS256', 'kid' => 'test'])).'.'.self::base64Url(json_encode($payload));
        openssl_sign($data, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $data.'.'.self::base64Url($signature);
    }

    private function login(string $username, array $claims = []): void
    {
        $this->claims = ['preferred_username' => $username] + $claims;
        $this->startAndFinishLogin();
    }

    private function startAndFinishLogin(): void
    {
        $this->client->request('GET', '/oidc/start');
        $params = $this->assertRedirectsToProvider('/auth');
        self::assertSame('http://localhost/oidc/callback', $params['redirect_uri']);
        self::assertSame('openid profile email', $params['scope']);
        $this->nonce = $params['nonce'];

        $this->client->request('GET', '/oidc/callback', ['state' => $params['state'], 'code' => 'code']);
    }

    /**
     * @return array<string, string> The parameters of the redirect
     */
    private function assertRedirectsToProvider(string $path): array
    {
        self::assertResponseRedirects();
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith($this->issuer.$path.'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);

        return $params;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function findUser(string $name): ?User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    public function testUserIsCreatedAndUpdated(): void
    {
        $this->login('oidc_login_test', ['email' => 'first@example.org', 'given_name' => 'First', 'family_name' => 'Last', 'groups' => ['admin']]);
        self::assertResponseRedirects('http://localhost/');

        $user = $this->findUser('oidc_login_test');
        self::assertTrue($user?->isSamlUser());
        self::assertFalse($user->isNeedPwChange());
        self::assertSame('first@example.org', $user->getEmail());
        self::assertSame('First', $user->getFirstName());
        self::assertSame('Last', $user->getLastName());
        self::assertSame($this->groupIds['admins'], $user->getGroup()?->getID());

        $this->client->getCookieJar()->clear();
        $this->login('oidc_login_test', ['email' => 'second@example.org', 'groups' => 'other']);
        self::assertResponseRedirects('http://localhost/');

        $updated = $this->findUser('oidc_login_test');
        self::assertSame($user->getID(), $updated?->getID());
        self::assertSame('second@example.org', $updated->getEmail());
        self::assertSame($this->groupIds['readonly'], $updated->getGroup()?->getID());
    }

    /**
     * Microsoft Entra ID returns the username and groups only in the ID token
     */
    public function testClaimsFromIdToken(): void
    {
        $this->claims = ['email' => 'userinfo@example.org', 'given_name' => 'First'];
        $this->idTokenClaims = ['preferred_username' => 'user@tenant.example', 'groups' => ['admin'], 'email' => 'token@example.org'];
        $this->startAndFinishLogin();
        self::assertResponseRedirects('http://localhost/');

        $user = $this->findUser('user@tenant.example');
        self::assertTrue($user?->isSamlUser());
        self::assertSame('First', $user->getFirstName());
        self::assertSame($this->groupIds['admins'], $user->getGroup()?->getID());
        //The userinfo endpoint takes precedence
        self::assertSame('userinfo@example.org', $user->getEmail());
    }

    public function testRolesAsObject(): void
    {
        //This is the format used by Zitadel
        $this->login('oidc_login_test', ['groups' => ['admin' => ['123456' => 'org.example']]]);
        self::assertResponseRedirects('http://localhost/');
        self::assertSame($this->groupIds['admins'], $this->findUser('oidc_login_test')?->getGroup()?->getID());
    }

    public function testSmallClockDifferenceIsAllowed(): void
    {
        $this->clockOffset = 30;
        $this->login('oidc_login_test');
        self::assertResponseRedirects('http://localhost/');

        $this->client->getCookieJar()->clear();
        $this->clockOffset = 200;
        $this->login('oidc_login_test');
        self::assertResponseRedirects('http://localhost/en/login');
    }

    public function testLoginPageOnOtherDomain(): void
    {
        $this->loginUrl = 'https://login.example.org';
        $this->client->request('GET', '/oidc/start');
        self::assertResponseStatusCodeSame(403);

        $this->boot(['OIDC_ENABLED' => '1', 'OIDC_LOGIN_URL' => $this->loginUrl.'/some/path']);
        $this->client->request('GET', '/oidc/start');
        self::assertResponseRedirects();
        self::assertStringStartsWith($this->loginUrl.'/auth?', $this->client->getResponse()->headers->get('Location'));
    }

    public function testMismatchingSubjectIsRejected(): void
    {
        $this->idTokenClaims = ['preferred_username' => 'oidc_login_test'];
        //A missing subject must not be taken from the ID token
        foreach (['other', null] as $subject) {
            $this->userInfoSubject = $subject;
            $this->startAndFinishLogin();
            self::assertResponseRedirects('http://localhost/en/login');
            self::assertNull($this->findUser('oidc_login_test'));
        }
    }

    public function testGroupIsKeptIfUpdateIsDisabled(): void
    {
        $this->boot(['OIDC_ENABLED' => '1', 'OIDC_UPDATE_GROUP_ON_LOGIN' => '0']);
        $this->login('oidc_login_test', ['groups' => ['admin']]);
        $this->findUser('oidc_login_test')->setGroup($this->em()->find(UserGroup::class, $this->groupIds['users']));
        $this->em()->flush();

        $this->client->getCookieJar()->clear();
        $this->login('oidc_login_test', ['groups' => ['admin']]);
        self::assertResponseRedirects('http://localhost/');
        self::assertSame($this->groupIds['users'], $this->findUser('oidc_login_test')?->getGroup()?->getID());
    }

    public function testLoginAsLocalUserIsRejected(): void
    {
        $before = $this->findUser('admin');

        $this->login('admin', ['email' => 'attacker@example.org', 'groups' => ['other']]);

        self::assertResponseRedirects('http://localhost/en/login');
        $after = $this->findUser('admin');
        self::assertSame($before->getEmail(), $after->getEmail());
        self::assertSame($before->getGroup()?->getID(), $after->getGroup()?->getID());
        self::assertFalse($after->isSamlUser());

        $entries = $this->em()->getRepository(LoginFailedLogEntry::class)->findAll();
        self::assertCount(1, $entries);
        self::assertSame(LoginFailureReason::ACCOUNT, $entries[0]->getReason());

        //The user is really not logged in
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseStatusCodeSame(401);
    }

    public function testInvalidCallbackIsRejected(): void
    {
        $this->client->request('GET', '/oidc/callback', ['state' => 'invalid', 'code' => 'code']);

        self::assertResponseRedirects('http://localhost/en/login');
        $entries = $this->em()->getRepository(LoginFailedLogEntry::class)->findAll();
        self::assertCount(1, $entries);
        self::assertSame(LoginFailureReason::SSO, $entries[0]->getReason());
    }

    public function testSecondFactorOfPartDBIsNotRequested(): void
    {
        //Converted users can still have 2FA configured from the time they were local users
        $this->findUser('user')->setSamlUser(true)->setGoogleAuthenticatorSecret('ABCDEFGHIJKLMNOP');
        $this->em()->flush();

        $this->login('user');
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();
    }

    public function testIdentityIsConfirmedAtProvider(): void
    {
        //The user authenticated long ago at the provider, so the login is not sufficient for sensitive actions
        $this->authTime = time() - 86400;
        $this->login('oidc_login_test', ['groups' => ['admin']]);

        $this->client->request('GET', '/en/user/api_token/create');
        $params = $this->assertRedirectsToProvider('/auth');
        self::assertSame('login', $params['prompt']);

        $this->authTime = time();
        $this->nonce = $params['nonce'];
        $this->client->request('GET', '/oidc/callback', ['state' => $params['state'], 'code' => 'code']);
        self::assertResponseRedirects('http://localhost/en/user/api_token/create');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testLogoutAtProvider(): void
    {
        $this->login('oidc_login_test');
        $crawler = $this->client->request('GET', '/en/user/settings');
        $this->client->submit($crawler->filter('form[action$="/logout"]')->form());
        $params = $this->assertRedirectsToProvider('/logout');
        self::assertSame('http://localhost/', $params['post_logout_redirect_uri']);
    }

    public function testLoginButton(): void
    {
        $this->client->request('GET', '/en/login');
        self::assertSelectorExists('a[href="/oidc/start"]');

        $this->boot(['OIDC_ENABLED' => '0']);
        $this->client->request('GET', '/en/login');
        self::assertSelectorNotExists('a[href="/oidc/start"]');
        foreach (['/oidc/start', '/oidc/callback'] as $path) {
            $this->client->request('GET', $path);
            //Unknown URLs are redirected to their localized variant first
            $this->client->followRedirect();
            self::assertResponseStatusCodeSame(404);
        }
    }
}
