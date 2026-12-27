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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pages which expose or change credentials must only be accessible with an interactive browser login, even if the
 * API token has a level high enough to grant the needed permissions.
 */
#[Group('slow')]
#[Group('DB')]
final class BrowserLoginRequiredTest extends WebTestCase
{
    private const URLS = [
        'system settings' => '/en/settings',
        'provider settings' => '/en/tools/info_providers/provider/digikey/settings',
        'oauth client connect' => '/en/oauth/client/ip_digikey_oauth/connect',
        'oauth client check' => '/en/oauth/client/ip_digikey_oauth/check',
    ];

    public static function tokenProvider(): \Generator
    {
        foreach (self::URLS as $name => $url) {
            yield $name.' with admin token' => [$url, APITokenFixtures::TOKEN_ADMIN];
            yield $name.' with full token' => [$url, APITokenFixtures::TOKEN_FULL];
        }
    }

    #[DataProvider('tokenProvider')]
    public function testApiTokensAreDenied(string $url, string $token): void
    {
        $client = static::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $client->request('GET', $url);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testBrowserLoginIsAllowed(): void
    {
        $client = static::createClient();
        $user = $client->getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $this->assertNotNull($user);
        $client->loginUser($user);

        $client->request('GET', self::URLS['provider settings']);
        $this->assertResponseIsSuccessful();

        //The connect route redirects to the external authorization page
        $client->request('GET', self::URLS['oauth client connect']);
        $this->assertResponseRedirects();
        $this->assertStringContainsString('digikey.com', (string) $client->getResponse()->headers->get('Location'));
    }
}
