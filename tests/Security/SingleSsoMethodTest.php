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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\RouterInterface;

/**
 * SAML and OIDC users can not be distinguished, so only one of the methods can be used at the same time.
 */
final class SingleSsoMethodTest extends WebTestCase
{
    private array $envBackup;
    private array $serverBackup;

    protected function setUp(): void
    {
        [$this->envBackup, $this->serverBackup] = [$_ENV, $_SERVER];
    }

    protected function tearDown(): void
    {
        [$_ENV, $_SERVER] = [$this->envBackup, $this->serverBackup];
        parent::tearDown();
    }

    public static function methodsProvider(): \Iterator
    {
        yield 'none' => ['0', '0', []];
        yield 'only SAML' => ['1', '0', ['saml_login', 'saml_acs']];
        yield 'only OIDC' => ['0', '1', ['oidc_login_start', 'oidc_login_check']];
        yield 'both' => ['1', '1', []];
        yield 'both, written differently' => ['true', '1', []];
    }

    /**
     * @param  list<string>  $expectedRoutes The login routes which must be available. All others must not
     */
    #[DataProvider('methodsProvider')]
    public function testMethods(string $saml, string $oidc, array $expectedRoutes): void
    {
        $_ENV['SAML_ENABLED'] = $_SERVER['SAML_ENABLED'] = $saml;
        $_ENV['OIDC_ENABLED'] = $_SERVER['OIDC_ENABLED'] = $oidc;
        $conflict = $saml !== '0' && $oidc !== '0';

        $client = self::createClient();
        $client->request('GET', '/en/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount($conflict ? 1 : 0, '#sso-conflict');
        self::assertSelectorCount($expectedRoutes === [] ? 0 : 1, 'a[href="/saml/login"], a[href="/oidc/start"]');

        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:check-requirements'));
        $tester->execute(['--only_issues' => true]);
        self::assertSame($conflict, str_contains($tester->getDisplay(), 'SAML_ENABLED and OIDC_ENABLED'));

        $router = self::getContainer()->get(RouterInterface::class);
        $available = [];
        foreach (['/saml/login' => 'GET', '/saml/acs' => 'POST', '/oidc/start' => 'GET', '/oidc/callback' => 'GET'] as $path => $method) {
            $router->getContext()->setMethod($method);
            $available[] = $router->match($path)['_route'];
        }
        //Unknown URLs are matched by the route which redirects to the localized URL
        $ssoRoutes = ['saml_login', 'saml_acs', 'oidc_login_start', 'oidc_login_check'];
        self::assertSame($expectedRoutes, array_values(array_intersect($available, $ssoRoutes)));
    }
}
