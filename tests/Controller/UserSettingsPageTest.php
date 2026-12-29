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

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('slow')]
#[Group('DB')]
final class UserSettingsPageTest extends WebTestCase
{
    #[TestWith([''])]
    #[TestWith(['123'])]
    public function testGoogleAuthenticatorIsNotEnabledWithoutValidCode(string $code): void
    {
        $client = $this->createLoggedInClient();
        $crawler = $client->request('GET', '/en/user/settings');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="tfa_google_settings"]')->form();
        $form['tfa_google_settings[google_confirmation]'] = $code;
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertFalse($em->getRepository(User::class)->findOneBy(['name' => 'admin'])->isGoogleAuthenticatorEnabled());
    }

    public function testMcpUrlContainsSubfolder(): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', 'http://localhost/partdb/index.php/en/user/settings', server: [
            'SCRIPT_NAME' => '/partdb/index.php',
            'SCRIPT_FILENAME' => '/var/www/partdb/index.php',
            'PHP_SELF' => '/partdb/index.php/en/user/settings',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button[data-clipboard-text="http://localhost/partdb/index.php/mcp"]');
    }

    public function testCspReportsAreSentToExistingUrl(): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', '/en/user/settings');

        self::assertMatchesRegularExpression('#report-uri https?://[^/\s]+/csp/report(;|$)#',
            (string) $client->getResponse()->headers->get('Content-Security-Policy'));
    }

    private function createLoggedInClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser(self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['name' => 'admin']));

        return $client;
    }
}
