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

namespace App\Tests\EntityListeners;

use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class TreeCacheInvalidationListenerTest extends WebTestCase
{
    public function testPermissionChangeUpdatesToolsTreeInAllLanguages(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        self::getContainer()->get(TagAwareCacheInterface::class)->clear();
        $client->loginUser($this->getUserByName('user'));

        $url = '/en/tools/reel_calc';
        $this->assertContains($url, $this->getToolLinks($client));

        //Somebody using the German interface changes the permissions of the user
        $request = new Request();
        $request->setLocale('de');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);
        $user = $this->getUserByName('user');
        self::getContainer()->get(PermissionManager::class)->setPermission($user, 'tools', 'reel_calculator', false);
        self::getContainer()->get('doctrine')->getManager()->flush();
        $requestStack->pop();

        $this->assertNotContains($url, $this->getToolLinks($client));
    }

    private function getUserByName(string $name): User
    {
        return self::getContainer()->get('doctrine')->getManager()->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    /**
     * @return string[]
     */
    private function getToolLinks(KernelBrowser $client): array
    {
        $client->request('GET', '/en/tree/tools');
        $this->assertResponseIsSuccessful();
        $links = [];
        $tree = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        array_walk_recursive($tree, static function (mixed $value, string|int $key) use (&$links): void {
            if ($key === 'href') {
                $links[] = $value;
            }
        });

        return $links;
    }
}
