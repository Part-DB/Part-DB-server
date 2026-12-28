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

namespace App\Tests\Controller\AdminPages;

use App\Entity\LabelSystem\LabelProfile;
use App\Entity\UserSystem\Group as UserGroup;
use App\Entity\UserSystem\User;
use App\Services\AdminPages\Extension\GroupAdminExtension;
use App\Services\AdminPages\Extension\UserAdminExtension;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Tests that elements created with the clone button are independent of the original element.
 */
#[Group('slow')]
#[Group('DB')]
final class AdminPageCloneTest extends WebTestCase
{
    private function createAdminClient(): KernelBrowser
    {
        return static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    public static function permissionHolderProvider(): \Iterator
    {
        yield 'group' => ['group', UserGroup::class, 'readonly'];
        yield 'user' => ['user', User::class, 'user'];
    }

    /**
     * @param class-string<User|UserGroup> $class
     */
    #[DataProvider('permissionHolderProvider')]
    public function testPermissionsOfOriginalAreKept(string $route, string $class, string $name): void
    {
        $client = $this->createAdminClient();
        $original = $this->em()->getRepository($class)->findOneBy(['name' => $name]);
        $this->assertNull($original->getPermissions()->getPermissionValue('users', 'delete'));

        $crawler = $client->request('GET', '/en/'.$route.'/'.$original->getID().'/clone');
        $form = $crawler->filter('form[name="'.$route.'_admin_form"]')->form();
        $field = $form[$route.'_admin_form[permissions][system][users][delete]'];
        $this->assertInstanceOf(ChoiceFormField::class, $field);
        $field->disableValidation()->setValue('true');
        $form[$route.'_admin_form[name]'] = 'cloned';
        $client->submit($form);
        $this->assertResponseRedirects();

        $this->em()->clear();
        $repo = $this->em()->getRepository($class);
        $this->assertTrue($repo->findOneBy(['name' => 'cloned'])->getPermissions()->getPermissionValue('users', 'delete'));
        $this->assertNull($repo->findOneBy(['name' => $name])->getPermissions()->getPermissionValue('users', 'delete'));
    }

    public function testOptionsOfOriginalLabelProfileAreKept(): void
    {
        $client = $this->createAdminClient();
        $original = $this->em()->getRepository(LabelProfile::class)->findOneBy([]);
        $id = $original->getID();
        $width = $original->getOptions()->getWidth();

        $crawler = $client->request('GET', '/en/label_profile/'.$id.'/clone');
        $client->submit($crawler->filter('form[name="label_profile_admin_form"]')->form([
            'label_profile_admin_form[name]' => 'cloned',
            'label_profile_admin_form[options][width]' => '123',
        ]));
        $this->assertResponseRedirects();

        $this->em()->clear();
        $repo = $this->em()->getRepository(LabelProfile::class);
        $this->assertEqualsWithDelta(123.0, $repo->findOneBy(['name' => 'cloned'])->getOptions()->getWidth(), 0.001);
        $this->assertEqualsWithDelta($width, $repo->find($id)->getOptions()->getWidth(), 0.001);
    }

    public static function editPermissionsProvider(): \Iterator
    {
        yield 'allowed' => [true];
        yield 'not allowed' => [false];
    }

    /**
     * Without the permission to edit permissions, a clone must not get any of the original (neither directly nor by its group).
     */
    #[DataProvider('editPermissionsProvider')]
    public function testPermissionsAreOnlyCopiedIfAllowed(bool $allowed): void
    {
        static::createClient();
        $current = $this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']);
        foreach (['users', 'groups'] as $permission) {
            static::getContainer()->get(PermissionManager::class)->setPermission($current, $permission, 'edit_permissions', $allowed);
        }
        static::getContainer()->get('security.token_storage')->setToken(
            new \Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken($current, 'main', $current->getRoles()));

        $group = (new UserGroup())->setParent(new UserGroup());
        $user = (new User())->setGroup($group);
        foreach ([[$group, GroupAdminExtension::class], [$user, UserAdminExtension::class]] as [$element, $extension]) {
            $element->getPermissions()->setPermissionValue('parts', 'delete', true);
            $clone = clone $element;
            static::getContainer()->get($extension)->onClone($clone);

            $this->assertSame($allowed ? true : null, $clone->getPermissions()->getPermissionValue('parts', 'delete'));
            $this->assertSame($allowed, ($clone instanceof User ? $clone->getGroup() : $clone->getParent()) !== null);
            $this->assertTrue($element->getPermissions()->getPermissionValue('parts', 'delete'));
        }
    }
}
