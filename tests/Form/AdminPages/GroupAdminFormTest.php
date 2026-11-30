<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Form\AdminPages;

use App\Entity\Attachments\GroupAttachment;
use App\Entity\Parameters\GroupParameter;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Form\AdminPages\GroupAdminForm;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Groups inherit the permissions of their parent group, so changing the parent must require the edit_permissions permission.
 */
final class GroupAdminFormTest extends KernelTestCase
{
    public static function userProvider(): \Iterator
    {
        yield 'without edit_permissions' => ['user', true];
        yield 'with edit_permissions' => ['admin', false];
    }

    #[DataProvider('userProvider')]
    public function testParentFieldDisabledWithoutEditPermissions(string $username, bool $expectDisabled): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get(RequestStack::class)->push($request);

        $em = $container->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => $username]);
        //Allow editing groups (in memory only), so only the edit_permissions permission decides
        $user->getPermissions()->setPermissionValue('groups', 'read', true);
        $user->getPermissions()->setPermissionValue('groups', 'edit', true);
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $group = $em->getRepository(Group::class)->findOneBy(['name' => 'users']);

        $form = $container->get(FormFactoryInterface::class)->create(GroupAdminForm::class, $group, [
            'attachment_class' => GroupAttachment::class,
            'parameter_class' => GroupParameter::class,
        ]);

        $this->assertFalse($form->get('name')->isDisabled());
        $this->assertSame($expectDisabled, $form->get('parent')->isDisabled());
    }
}
