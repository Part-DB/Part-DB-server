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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UserControllerTest extends WebTestCase
{
    private const NON_EXISTING_USER_INFO = '/en/user/99999/info';

    public static function loginRequiredProvider(): \Generator
    {
        yield ['/en/user/info'];
        yield [self::NON_EXISTING_USER_INFO];
        yield ['/en/user/settings'];
    }

    #[DataProvider('loginRequiredProvider')]
    public function testAnonymousHasToLogIn(string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url);

        self::assertResponseStatusCodeSame(401);
    }

    public function testOwnInfoPage(): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', '/en/user/info');

        self::assertResponseIsSuccessful();
    }

    public function testInfoPageOfOtherUser(): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', '/en/user/'.User::ID_ANONYMOUS.'/info');

        self::assertResponseIsSuccessful();
    }

    public function testNonExistingUserIsNotFound(): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', self::NON_EXISTING_USER_INFO);

        self::assertResponseStatusCodeSame(404);
    }

    private function createLoggedInClient(): KernelBrowser
    {
        $client = self::createClient();
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'user']);
        $client->loginUser($user);

        return $client;
    }
}
