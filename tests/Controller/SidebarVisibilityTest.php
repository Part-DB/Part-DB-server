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

namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The sidebar must only show the panels the user is allowed to see, and must not be rendered at all,
 * if the user is not allowed to see any of them (e.g. an anonymous user without any permissions).
 */
#[Group('DB')]
#[Group('slow')]
final class SidebarVisibilityTest extends WebTestCase
{
    public function testSidebarIsShownForAdmin(): void
    {
        $client = $this->loginAs('admin');
        $crawler = $client->request('GET', '/en/user/settings');
        $this->assertResponseIsSuccessful();

        $this->assertCount(1, $crawler->filter('#sidebar-container'));
        $this->assertCount(1, $crawler->filter('#sidebar-toggle-button'));
        //Default settings: categories, projects and tools
        $this->assertCount(3, $crawler->filter('#sidebar [data-controller="elements--sidebar-tree"]'));
    }

    public function testSidebarIsNotRenderedWithoutPermissions(): void
    {
        $client = $this->loginAs('noread');
        $crawler = $client->request('GET', '/en/user/settings');
        $this->assertResponseIsSuccessful();

        $this->assertCount(0, $crawler->filter('#sidebar-container'));
        $this->assertCount(0, $crawler->filter('#sidebar-toggle-button'));
        $this->assertCount(0, $crawler->filter('[data-bs-target="#sidebar-container"]'));
        //The content takes the full width
        $this->assertCount(0, $crawler->filter('#main.offset-md-3'));
    }

    public function testSidebarIsShownForAnonymousWithReadPermissions(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/en/');
        $this->assertResponseIsSuccessful();

        $this->assertCount(1, $crawler->filter('#sidebar-container'));
    }

    public function testSidebarIsNotRenderedForAnonymousWithoutPermissions(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $anonymous = $em->find(User::class, User::ID_ANONYMOUS);
        $anonymous->setGroup(null);
        static::getContainer()->get(PermissionManager::class)->setAllPermissions($anonymous, false);
        $em->flush();

        $crawler = $client->request('GET', '/en/login');
        $this->assertResponseIsSuccessful();

        $this->assertCount(0, $crawler->filter('#sidebar-container'));
        $this->assertCount(0, $crawler->filter('#sidebar-toggle-button'));
    }

    private function loginAs(string $username): KernelBrowser
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => $username]);
        $this->assertNotNull($user, "Fixture user '$username' not found.");
        $client->loginUser($user);

        return $client;
    }
}
