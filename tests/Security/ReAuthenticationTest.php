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

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\User;
use App\EventListener\SamlAuthenticationProofListener;
use App\Security\ReAuthenticationEntryPoint;
use App\Tests\Controller\CsrfTokenTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Nbgrp\OneloginSamlBundle\Onelogin\AuthRegistryInterface;
use Nbgrp\OneloginSamlBundle\Security\Http\Authenticator\Passport\Badge\SamlAttributesBadge;
use OneLogin\Saml2\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Sensitive actions require, that the user has proven their identity recently.
 */
#[Group('slow')]
#[Group('DB')]
final class ReAuthenticationTest extends WebTestCase
{
    use CsrfTokenTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    private function user(string $name): User
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    private function loginWithAge(int $seconds, string $name = 'admin'): void
    {
        $this->client->loginUser($this->user($name), 'main', ['auth_proofs' => ['pwd' => time() - $seconds]]);
    }

    private function countTokens(): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->count([]);
    }

    public static function sensitivePagesProvider(): \Generator
    {
        yield 'API token' => ['/en/user/api_token/create'];
        yield 'security key' => ['/en/webauthn/register'];
        yield 'system settings' => ['/en/settings'];
        yield 'provider settings' => ['/en/tools/info_providers/provider/digikey/settings'];
        yield 'edit user' => ['/en/user/1/edit'];
        yield 'new user' => ['/en/user/new'];
        yield 'new group' => ['/en/group/new'];
    }

    #[DataProvider('sensitivePagesProvider')]
    public function testSensitivePagesRequireRecentLogin(string $url): void
    {
        $this->loginWithAge(1800);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->loginWithAge(5400);
        $this->client->request('GET', $url);
        self::assertResponseRedirects('/en/login');
    }

    public function testNormalPagesAreStillAccessible(): void
    {
        $this->loginWithAge(5400);
        $this->client->request('GET', '/en/user/info');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();
    }

    public function testUserReturnsToPageAfterConfirmation(): void
    {
        $this->loginWithAge(5400);
        $this->client->request('GET', '/en/user/api_token/create');
        $crawler = $this->client->followRedirect();

        self::assertCount(1, $crawler->filter('#confirm-identity-hint'));
        $username = $crawler->filter('input[name="_username"]');
        self::assertSame('admin', $username->attr('value'));
        self::assertNotNull($username->attr('readonly'));

        //A wrong password does not help, and the page still asks for a confirmation
        $form = $crawler->filter('form:has(input[name="_password"])')->form(['_password' => 'wrong']);
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#confirm-identity-hint'));

        $this->client->submit($crawler->filter('form:has(input[name="_password"])')->form(['_password' => 'test']));
        self::assertResponseRedirects('http://localhost/en/user/api_token/create');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#confirm-identity-hint');
    }

    public function testRememberMeChoiceIsKept(): void
    {
        $this->loginWithAge(5400);
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('REMEMBERME', 'something'));
        $this->client->request('GET', '/en/user/api_token/create');
        $crawler = $this->client->followRedirect();

        self::assertNotNull($crawler->filter('input[name="_remember_me"]')->attr('checked'));
    }

    public function testFormIsNotAppliedAndUserReturnsToIt(): void
    {
        $this->loginWithAge(60);
        $crawler = $this->client->request('GET', '/en/user/api_token/create');
        $form = $crawler->filter('form[name="form"]')->form(['form[name]' => 'Test']);
        $count = $this->countTokens();

        //The login gets too old, while the user fills out the form
        $this->loginWithAge(5400);
        $this->client->submit($form, [], ['HTTP_REFERER' => 'http://localhost/en/user/api_token/create']);
        self::assertResponseRedirects('/en/login');
        self::assertSame($count, $this->countTokens());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Please repeat the action', $crawler->html());
        $this->client->submit($crawler->filter('form:has(input[name="_password"])')->form(['_password' => 'test']));
        self::assertResponseRedirects('http://localhost/en/user/api_token/create');
    }

    public function testDisablingAuthenticatorAppRequiresRecentLogin(): void
    {
        $this->loginWithAge(5400);
        $this->client->request('POST', '/en/user/settings', ['tfa_google_settings' => ['submit' => '']]);
        self::assertResponseRedirects('/en/login');

        $this->client->request('POST', '/en/user/settings', ['backup_codes' => ['reset_codes' => '']]);
        self::assertResponseRedirects('/en/login');
    }

    public function testRemovingTwoFactorAndShowingBackupCodesRequiresVeryRecentLogin(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $this->user('admin');
        $user->setGoogleAuthenticatorSecret('ABCDEFGHIJKLMNOP');
        $user->setBackupCodes(['code1', 'code2']);
        $entityManager->flush();

        //This is recent, but not very recent
        $this->loginWithAge(1800);
        $this->client->request('GET', '/en/user/2fa_backup_codes');
        self::assertResponseRedirects('/en/login');

        $crawler = $this->client->request('GET', '/en/user/settings');
        $disableForm = $crawler->filter('form[name="tfa_google_settings"]')->form();
        $this->client->submit($disableForm);
        self::assertResponseRedirects('/en/login');
        self::assertTrue($this->user('admin')->isGoogleAuthenticatorEnabled());

        $this->client->request('DELETE', '/en/user/u2f_delete', [
            '_token' => $this->createCsrfToken($this->client, 'u2f_delete'),
            'webauthn_key_id' => 1,
        ]);
        self::assertResponseRedirects('/en/login');

        $this->loginWithAge(600);
        $this->client->request('GET', '/en/user/2fa_backup_codes');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/en/user/settings');
        $this->client->submit($crawler->filter('form[name="tfa_google_settings"]')->form());
        self::assertResponseRedirects('/en/user/settings');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertFalse($this->user('admin')->isGoogleAuthenticatorEnabled());
    }

    public function testResettingTwoFactorOfOtherUserRequiresVeryRecentLogin(): void
    {
        $user = $this->user('user');
        $user->setGoogleAuthenticatorSecret('ABCDEFGHIJKLMNOP');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $url = '/en/user/'.$user->getID().'/edit';

        foreach ([1800 => true, 600 => false] as $age => $stillEnabled) {
            $this->loginWithAge($age);
            //The page itself only needs a recent login
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();

            $this->client->request('POST', $url, [
                'reset_2fa' => '',
                '_token' => $this->createCsrfToken($this->client, 'reset_2fa'.$user->getID()),
            ]);
            if ($stillEnabled) {
                self::assertResponseRedirects('/en/login');
            }
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            self::assertSame($stillEnabled, $this->user('user')->isGoogleAuthenticatorEnabled());
        }
    }

    public function testAuthenticatorAppSetupIsHiddenUntilConfirmation(): void
    {
        $this->loginWithAge(5400);
        $crawler = $this->client->request('GET', '/en/user/settings');
        self::assertCount(1, $crawler->filter('#tfa-confirm-identity'));
        self::assertCount(0, $crawler->filter('input[name="tfa_google_settings[google_confirmation]"]'));

        $this->client->click($crawler->filter('#tfa-confirm-identity')->link());
        self::assertResponseRedirects('/en/login');

        $this->loginWithAge(60);
        $crawler = $this->client->request('GET', '/en/user/settings');
        self::assertCount(0, $crawler->filter('#tfa-confirm-identity'));
        self::assertCount(1, $crawler->filter('input[name="tfa_google_settings[google_confirmation]"]'));
    }

    public function testApiTokensAreNotRedirected(): void
    {
        $this->client->request('GET', '/en/settings', server: ['HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_FULL]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testScriptsGetAnError(): void
    {
        $this->loginWithAge(5400);
        $this->client->request('GET', '/en/settings', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    private function entryPoint(?Auth $auth = null, ?ReAuthenticationEntryPointInterface $oidc = null): ReAuthenticationEntryPoint
    {
        $registry = $this->createStub(AuthRegistryInterface::class);
        if ($auth !== null) {
            $registry->method('getDefaultService')->willReturn($auth);
        }

        return new ReAuthenticationEntryPoint(self::getContainer()->get(UrlGeneratorInterface::class), $registry, $auth !== null,
            $oidc ?? $this->createStub(ReAuthenticationEntryPointInterface::class), $oidc !== null);
    }

    private function request(string $method = 'GET', array $server = []): Request
    {
        $request = Request::create('http://localhost/en/user/api_token/create', $method, server: $server);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    public function testExternalRefererIsNotUsed(): void
    {
        $request = $this->request('POST', ['HTTP_REFERER' => 'http://localhost.evil.example/']);
        $this->entryPoint()->startReAuthentication($request, new UsernamePasswordToken($this->user('admin'), 'main'));

        self::assertStringNotContainsString('evil', $request->getSession()->get('_security.main.target_path'));
    }

    public function testImpersonatorConfirmsOwnIdentity(): void
    {
        $request = $this->request();
        $request->getSession()->set('_security.main.target_path', $request->getUri());
        $token = new SwitchUserToken($this->user('user'), 'main', [], new UsernamePasswordToken($this->user('admin'), 'main'));
        $this->entryPoint()->startReAuthentication($request, $token);

        self::assertSame('admin', $request->getSession()->get('_security.last_username'));
        self::assertStringNotContainsString('api_token', $request->getSession()->get('_security.main.target_path'));
    }

    public function testSamlUsersAreSentToIdentityProvider(): void
    {
        $request = $this->request();
        $request->getSession()->set('_security.main.target_path', $request->getUri());

        $auth = $this->createMock(Auth::class);
        $auth->expects(self::once())->method('login')
            ->with($request->getUri(), [], true, false, true)
            ->willReturn('https://idp.example/sso');

        $user = (new User())->setName('saml')->setSamlUser(true);
        $response = $this->entryPoint($auth)->startReAuthentication($request, new UsernamePasswordToken($user, 'main'));

        self::assertSame('https://idp.example/sso', $response->headers->get('Location'));
    }

    public function testOidcUsersAreSentToIdentityProvider(): void
    {
        $request = $this->request();
        $token = new UsernamePasswordToken((new User())->setName('oidc')->setSamlUser(true), 'main');
        $oidc = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $oidc->expects(self::once())->method('startReAuthentication')->with($request, $token)
            ->willReturn(new RedirectResponse('https://idp.example/auth'));

        $response = $this->entryPoint(oidc: $oidc)->startReAuthentication($request, $token);

        self::assertSame('https://idp.example/auth', $response->headers->get('Location'));
    }

    public function testSamlLoginsAreRecorded(): void
    {
        $user = (new User())->setName('saml')->setSamlUser(true);
        $token = new UsernamePasswordToken($user, 'main');
        $passport = new SelfValidatingPassport(new UserBadge('saml', static fn () => $user), [new SamlAttributesBadge([])]);

        (new SamlAuthenticationProofListener())(new LoginSuccessEvent($this->createStub(AuthenticatorInterface::class),
            $passport, $token, new Request(), null, 'main'));

        self::assertEqualsWithDelta(time(), max($token->getAuthenticationProofs()), 5);
    }
}
