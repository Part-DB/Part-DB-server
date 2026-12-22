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

use App\Entity\LogSystem\UserNotAllowedLogEntry;
use App\Entity\Parts\Category;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Services\Misc\ConsoleInfoHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Regression tests for GHSA-wcw5-rmgc-r3mg: A request which is rejected with 403 must not change anything.
 */
#[TestGroup('slow')]
#[TestGroup('DB')]
final class AccessDeniedDoesNotPersistChangesTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        //Behave like in a web request, as log entries created on CLI are not associated with a user
        $consoleInfo = $this->createStub(ConsoleInfoHelper::class);
        $consoleInfo->method('isCLI')->willReturn(false);
        $this->client->getContainer()->set(ConsoleInfoHelper::class, $consoleInfo);
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function loginReadOnlyUser(): User
    {
        $user = new User();
        $user->setName('readonly_user');
        $user->setPassword('invalid');
        $user->setNeedPwChange(false);
        $user->setGroup($this->em()->getRepository(Group::class)->findOneBy(['name' => 'readonly']));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->client->loginUser($user);

        return $user;
    }

    public static function formProvider(): \Iterator
    {
        yield 'project' => [Project::class, 'project', 'project_admin_form', ['description' => 'changed'], 'getDescription'];
        yield 'category' => [Category::class, 'category', 'category_admin_form', ['comment' => 'x', 'eda_info' => ['reference_prefix' => 'changed']], 'getEdaInfo'];
    }

    /**
     * @param class-string<Project|Category> $class
     */
    #[DataProvider('formProvider')]
    public function testDeniedEditIsNotSaved(string $class, string $path, string $formName, array $data, string $getter): void
    {
        $element = new $class();
        $element->setName('Element');
        $this->em()->persist($element);
        $this->em()->flush();
        $id = $element->getID();

        $user = $this->loginReadOnlyUser();
        $userId = $user->getID();
        $this->em()->clear();

        $this->client->request('POST', "/en/$path/$id/edit", [$formName => $data + ['save' => '', '_token' => 'csrf-token']],
            [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(403);

        $this->em()->clear();
        $element = $this->em()->find($class, $id);
        if ($element instanceof Category) {
            self::assertNull($element->getEdaInfo()->getReferencePrefix());
        } else {
            self::assertSame('', $element->{$getter}());
        }

        //The denied access is still logged for the correct user
        $log = $this->em()->getRepository(UserNotAllowedLogEntry::class)->findOneBy([], ['id' => 'DESC']);
        self::assertSame($userId, $log?->getUser()?->getID());
        self::assertSame("/en/$path/$id/edit", $log->getPath());
    }
}
