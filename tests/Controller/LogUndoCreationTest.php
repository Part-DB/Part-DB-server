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

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Undoing the creation of an element deletes it, so the same restrictions as for a normal deletion must apply.
 */
#[TestGroup('slow')]
#[TestGroup('DB')]
final class LogUndoCreationTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function createUser(string $name): User
    {
        $user = new User();
        $user->setName($name);
        $user->setPassword('invalid');
        $user->setNeedPwChange(false);
        $user->setGroup($this->em()->getRepository(Group::class)->findOneBy(['name' => 'admins']));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createCategory(string $name, ?Category $parent = null): Category
    {
        $category = new Category();
        $category->setName($name);
        $category->setParent($parent);
        $this->em()->persist($category);
        $this->em()->flush();

        return $category;
    }

    /**
     * Undoes the creation of the given element as the given user, and returns the element afterwards (null if deleted).
     * @template T of AbstractDBElement
     * @param  T  $element
     * @return T|null
     */
    private function undoCreation(AbstractDBElement $element, User $user): ?AbstractDBElement
    {
        $class = $element::class;
        $id = $element->getID();

        $entry = new ElementCreatedLogEntry($element);
        $this->em()->persist($entry);
        $this->em()->flush();

        $this->client->loginUser($user);
        //The first request uses the same entity manager, so ensure that it starts with a clean state
        $this->em()->clear();

        $crawler = $this->client->request('GET', '/en/log/undo', ['undo' => $entry->getID(), 'redirect_back' => '/en/']);
        //The preview is not shown, if the element can not be deleted
        if (!$this->client->getResponse()->isSuccessful()) {
            $this->em()->clear();

            return $this->em()->find($class, $id);
        }
        $token = $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/en/log/undo', ['undo' => $entry->getID(), '_token' => $token, 'hash' => $crawler->filter('form[action$="/log/undo"] input[name="hash"]')->first()->attr('value'), 'redirect_back' => '/en/']);

        $this->em()->clear();

        return $this->em()->find($class, $id);
    }

    public function testOwnUserCanNotBeDeleted(): void
    {
        $user = $this->createUser('own_user');
        self::assertNotNull($this->undoCreation($user, $user));
        self::assertResponseRedirects();
    }

    public function testAnonymousUserCanNotBeDeleted(): void
    {
        $anonymous = $this->em()->find(User::class, User::ID_ANONYMOUS);
        self::assertNotNull($this->undoCreation($anonymous, $this->createUser('undo_admin')));
        self::assertResponseRedirects();
    }

    public function testOtherUserCanBeDeleted(): void
    {
        self::assertNull($this->undoCreation($this->createUser('other'), $this->createUser('undo_admin')));
        self::assertResponseRedirects();
    }

    public function testElementContainingPartsCanNotBeDeleted(): void
    {
        $category = $this->createCategory('With part');
        $part = new Part();
        $part->setName('Part');
        $part->setCategory($category);
        $this->em()->persist($part);
        $this->em()->flush();

        self::assertNotNull($this->undoCreation($category, $this->createUser('undo_admin')));
        self::assertResponseRedirects();
    }

    public function testChildrenAreMovedToTheParent(): void
    {
        $root = $this->createCategory('Root');
        $middle = $this->createCategory('Middle', $root);
        $child = $this->createCategory('Child', $middle);

        self::assertNull($this->undoCreation($middle, $this->createUser('undo_admin')));
        self::assertSame($root->getID(), $this->em()->find(Category::class, $child->getID())->getParent()?->getID());
    }

    public function testDeletePermissionIsNeeded(): void
    {
        $user = $this->createUser('no_delete');
        //The revert permission is still inherited from the group
        self::getContainer()->get(PermissionManager::class)->setPermission($user, 'categories', 'delete', false);
        $this->em()->flush();

        self::assertNotNull($this->undoCreation($this->createCategory('Protected'), $user));
        self::assertResponseStatusCodeSame(403);
    }
}
