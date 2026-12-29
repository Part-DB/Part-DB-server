<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group("slow")]
#[Group("DB")]
final class PartListsControllerTest extends WebTestCase
{
    use CsrfTokenTestTrait;

    private KernelBrowser $client;

    private function login(string $username): User
    {
        $this->client = static::createClient();
        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy(['name' => $username]);
        $this->assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);

        return $user;
    }

    private function loginReadOnlyUser(): void
    {
        $user = $this->login('user');
        $permissions = static::getContainer()->get(PermissionManager::class);
        $permissions->setPermission($user, 'parts', 'read', true);
        $permissions->setPermission($user, 'parts', 'edit', false);
        $permissions->setPermission($user, 'parts', 'delete', false);
        $permissions->setPermission($user, 'labels', 'create_labels', true);
        $this->getEntityManager()->flush();
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function submitAction(string $action, string $target = '', string $ids = '1'): void
    {
        $this->client->request('POST', '/en/table/action', [
            '_token' => $this->createCsrfToken($this->client, 'table_action'),
            'redirect_back' => '/en/parts',
            'ids' => $ids,
            'action' => $action,
            'target' => $target,
        ]);
    }

    /**
     * @return array<string, array>
     */
    private function getFlashes(): array
    {
        return $this->client->getRequest()->getSession()->getFlashBag()->peekAll();
    }

    public function testExportSendsIdsInTheRequestBody(): void
    {
        $this->loginReadOnlyUser();

        //The export only needs read access
        $this->submitAction('export_json', '1', '1,2');
        //Nothing was done yet, so there must be no success message
        self::assertArrayNotHasKey('success', $this->getFlashes());
        self::assertResponseRedirects('/en/parts/export?format=json&level=simple', 307);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(2, json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testExportViaUrlIsStillPossible(): void
    {
        $this->loginReadOnlyUser();

        $this->client->request('GET', '/en/parts/export?format=json&level=simple&ids=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testLabelsOnlyNeedReadAccess(): void
    {
        $this->loginReadOnlyUser();

        $this->submitAction('generate_label');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public static function modifyingActionsProvider(): \Iterator
    {
        yield ['set_needs_review', ''];
        yield ['favorite', ''];
        yield ['delete', ''];
        yield ['change_category', '2'];
        yield ['change_footprint', ''];
        yield ['change_location', '1'];
        yield ['download_external_attachments', ''];
    }

    #[DataProvider('modifyingActionsProvider')]
    public function testModifyingActionsAreDeniedWithReadAccess(string $action, string $target): void
    {
        $this->loginReadOnlyUser();

        $this->submitAction($action, $target);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->getEntityManager()->find(Part::class, 1));
    }

    public function testActionsAreDeniedWithoutReadAccess(): void
    {
        $this->login('noread');

        $this->submitAction('generate_label_lot');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAddToProjectWithoutTarget(): void
    {
        $this->login('admin');

        $this->submitAction('add_to_project');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/en/project/add_parts', $this->client->getRequest()->getUri());
    }

    public function testNotSelectableTargetIsRejected(): void
    {
        $this->login('admin');
        $em = $this->getEntityManager();
        $old_category = $em->find(Part::class, 1)->getCategory()->getID();
        $em->find(Category::class, 2)->setNotSelectable(true);
        $em->flush();
        self::assertNotSame(2, $old_category);

        $this->submitAction('change_category', '2');
        self::assertResponseRedirects('/en/parts');
        self::assertArrayHasKey('error', $this->getFlashes());
        self::assertArrayNotHasKey('success', $this->getFlashes());

        $em = $this->getEntityManager();
        $em->clear();
        self::assertSame($old_category, $em->find(Part::class, 1)->getCategory()->getID());
    }

    public function testSuccessMessage(): void
    {
        $this->login('admin');

        $this->submitAction('set_needs_review');
        self::assertResponseRedirects('/en/parts');
        self::assertArrayHasKey('success', $this->getFlashes());
    }

    public function testNoPartsSelected(): void
    {
        $this->login('admin');

        $this->submitAction('set_needs_review', '', '');
        self::assertResponseRedirects('/en/parts');
        self::assertArrayHasKey('error', $this->getFlashes());
        self::assertArrayNotHasKey('success', $this->getFlashes());
    }

    /** The search page lists the options that were really used */
    #[DataProvider('searchOptionProvider')]
    public function testSearchPageShowsUsedOptions(string $parameter, string $label): void
    {
        $this->login('admin');
        $crawler = $this->client->request('GET', '/en/parts/search?keyword=test&'.$parameter.'=1');
        self::assertResponseIsSuccessful();

        $checked = $crawler->filter('#searchInfo input[checked] ~ label')->each(static fn ($node) => $node->text());
        self::assertSame([$label], $checked);
    }

    public static function searchOptionProvider(): \Iterator
    {
        yield ['name', 'Name'];
        yield ['dbid', 'ID'];
        yield ['ipn', 'Internal Part Number (IPN)'];
        yield ['regex', 'Reg.Ex. Matching'];
        yield ['extensive', 'Extensive Matching'];
        yield ['wildcard', 'Treat % and _ as wildcards'];
    }
}
