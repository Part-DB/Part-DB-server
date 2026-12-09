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

use App\DataTables\Filters\PartFilter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\UserSystem\CustomView;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[Group('DB')]
final class CustomViewControllerTest extends WebTestCase
{
    private const FILTER_QUERY = 'part_filter%5Bname%5D%5Boperator%5D=%3D&part_filter%5Bname%5D%5Bvalue%5D=Part%201&part_filter%5Bsubmit%5D=';

    private const SAVE_FORM = 'form[action$="/views/save"]';

    private string $defaultTimezone = 'UTC';

    protected function setUp(): void
    {
        //The timezone of the logged-in user is set as the default timezone of PHP
        $this->defaultTimezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
        parent::tearDown();
    }

    private function createClientAs(string $username): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser($this->getUser($username));

        return $client;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function getUser(string $username): User
    {
        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy(['name' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function createView(string $owner, bool $shared, string $name = 'Test view', ?callable $filterChanger = null): CustomView
    {
        $filter = static::getContainer()->get(PartFilter::class);
        $filter->favorite->setValue(true);
        if ($filterChanger !== null) {
            $filterChanger($filter);
        }

        $view = (new CustomView())
            ->setOwner($this->getUser($owner))
            ->setShared($shared)
            ->setFilter($filter);
        $view->setName($name);
        $this->getEntityManager()->persist($view);
        $this->getEntityManager()->flush();

        return $view;
    }

    private function findView(string $name): ?CustomView
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->getRepository(CustomView::class)->findOneBy(['name' => $name]);
    }

    /**
     * Returns the fields of the save form of the given part list page, to send them with changed values
     * @return array<string, string>
     */
    private function getSaveFormValues(KernelBrowser $client, string $partList): array
    {
        $crawler = $client->request('GET', $partList);
        self::assertResponseIsSuccessful();

        return $crawler->filter(self::SAVE_FORM)->form()->getValues();
    }

    /**
     * Returns the filter of the list, which would be saved as view
     * @return array{version: int, constraints: array<string, mixed>}
     */
    private function getSaveFormFilter(Crawler $crawler): array
    {
        return json_decode((string) $crawler->filter(self::SAVE_FORM.' input[name="filter"]')->attr('value'), true,
            flags: JSON_THROW_ON_ERROR);
    }

    public function testUserSavesTheFilterOfAListAndOpensTheView(): void
    {
        $client = $this->createClientAs('user');

        $crawler = $client->request('GET', '/en/parts?'.self::FILTER_QUERY);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter(self::SAVE_FORM);
        self::assertCount(1, $form);
        //Users without the share permission can only save their own views
        self::assertCount(0, $form->filter('input[name="shared"]'));

        $client->submit($form->form(['name' => 'My parts']));
        $view = $this->findView('My parts');
        self::assertInstanceOf(CustomView::class, $view);
        self::assertResponseRedirects('/en/view/'.$view->getID().'/parts');
        self::assertSame('user', $view->getOwner()?->getUsername());
        self::assertFalse($view->isShared());
        //MySQL does not keep the order of the keys in JSON columns
        self::assertEquals(['version' => PartFilter::NORMALIZED_VERSION, 'constraints' => [
            'name' => ['operator' => '=', 'value' => 'Part 1'],
        ]], $view->getFilter());
        self::assertNull($view->getTableOrder());

        //The view shows its filter in the filter form, so that it can be refined
        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        self::assertSame('Part 1', $crawler->filter('input[name="part_filter[name][value]"]')->attr('value'));
        //The owner can update the filter of the view from there
        self::assertCount(1, $crawler->filter(self::SAVE_FORM.' button[name="update"]'));

        //The view is listed in the tree of the views
        $client->request('GET', '/en/tree/custom_views');
        self::assertStringContainsString('My parts', (string) $client->getResponse()->getContent());
    }

    public function testTheFixedConstraintOfAListIsPartOfTheView(): void
    {
        $client = $this->createClientAs('user');
        $values = $this->getSaveFormValues($client, '/en/category/1/parts');

        $client->request('POST', '/en/views/save', ['name' => 'Category view'] + $values);
        $view = $this->findView('Category view');
        self::assertInstanceOf(CustomView::class, $view);
        self::assertSame(1, $view->getFilter()['constraints']['category']['value']);
    }

    public function testTheSearchCanNotBeSavedAsView(): void
    {
        $client = $this->createClientAs('user');
        $crawler = $client->request('GET', '/en/parts/search?keyword=Part');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::SAVE_FORM));
    }

    public function testTheSortOrderIsSavedAndValidated(): void
    {
        $client = $this->createClientAs('user');
        $values = $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY);

        $client->request('POST', '/en/views/save', ['name' => 'Sorted', 'sort_column' => 'ipn', 'sort_direction' => 'desc'] + $values);
        $view = $this->findView('Sorted');
        self::assertSame(['ipn', 'desc'], $view?->getTableOrder());
        //The sort order of the view takes precedence over the one saved in the browser for the part tables
        $crawler = $client->request('GET', '/en/view/'.$view?->getID().'/parts');
        self::assertCount(1, $crawler->filter('form[data-dt-fixed-order="true"]'));
        $crawler = $client->request('GET', '/en/parts');
        self::assertCount(0, $crawler->filter('form[data-dt-fixed-order]'));

        $client->request('POST', '/en/views/save', ['name' => 'Invalid column', 'sort_column' => 'part.secret'] + $values);
        self::assertResponseRedirects();
        self::assertNull($this->findView('Invalid column'));

        $client->request('POST', '/en/views/save', ['name' => 'Invalid direction', 'sort_column' => 'name', 'sort_direction' => 'sideways'] + $values);
        self::assertNull($this->findView('Invalid direction'));
    }

    public function testTheFilterIsValidated(): void
    {
        $client = $this->createClientAs('user');
        $values = $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY);

        $client->request('POST', '/en/views/save', ['name' => 'Invalid filter',
            'filter' => '{"version":1,"constraints":{"name":{"operator":"DROP","value":"x"}}}'] + $values);
        //Back to the part list
        self::assertResponseRedirects();
        self::assertStringStartsWith('/en/parts?', (string) $client->getResponse()->headers->get('Location'));
        self::assertNull($this->findView('Invalid filter'));

        $client->request('POST', '/en/views/save', ['name' => 'No JSON', 'filter' => 'part_filter[name]=x'] + $values);
        self::assertNull($this->findView('No JSON'));

        //Without a name, nothing is saved
        $client->request('POST', '/en/views/save', ['name' => ' '] + $values);
        self::assertSame(0, $this->getEntityManager()->getRepository(CustomView::class)->count([]));
    }

    public function testSharedDateTimesKeepTheirPointInTime(): void
    {
        $client = $this->createClientAs('admin');
        $this->getUser('admin')->setTimezone('Europe/Berlin');
        $this->getUser('user')->setTimezone('America/New_York');
        $this->getEntityManager()->flush();

        $query = http_build_query(['part_filter' => ['lastModified' => ['operator' => '>', 'value1' => '2026-01-15T12:00']]]);
        $client->request('POST', '/en/views/save', ['name' => 'Changed recently', 'shared' => '1']
            + $this->getSaveFormValues($client, '/en/parts?'.$query));

        $view = $this->findView('Changed recently');
        self::assertInstanceOf(CustomView::class, $view);
        self::assertTrue($view->isShared());
        self::assertSame('2026-01-15T12:00:00+01:00', $view->getFilter()['constraints']['lastModified']['value1']);

        //Noon in Berlin is 6:00 in New York
        $client->loginUser($this->getUser('user'));
        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-01-15T06:00', $crawler->filter('input[name="part_filter[lastModified][value1]"]')->attr('value'));
    }

    public function testAViewWithADeletedElementShowsAWarning(): void
    {
        $client = $this->createClientAs('user');
        $footprint = new Footprint();
        $footprint->setName('Footprint to delete');
        $this->getEntityManager()->persist($footprint);
        //The view refers to the footprint by its ID
        $this->getEntityManager()->flush();
        $view = $this->createView('user', false, 'With footprint',
            static fn(PartFilter $filter) => $filter->footprint->setOperator('=')->setValue($footprint));
        $this->getEntityManager()->remove($footprint);
        $this->getEntityManager()->flush();

        $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        //The flash messages are rendered in a template for the toasts
        self::assertStringContainsString('could not be applied', (string) $client->getResponse()->getContent());
    }

    public function testAdminCanShareViews(): void
    {
        $client = $this->createClientAs('admin');

        $crawler = $client->request('GET', '/en/parts?'.self::FILTER_QUERY);
        $client->submit($crawler->filter(self::SAVE_FORM)->form(['name' => 'Shared parts', 'shared' => '1']));

        self::assertTrue($this->findView('Shared parts')?->isShared());
    }

    public function testSharedFlagIsIgnoredWithoutSharePermission(): void
    {
        $client = $this->createClientAs('user');

        $client->request('POST', '/en/views/save', ['name' => 'Not shared', 'shared' => '1']
            + $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY));

        self::assertFalse($this->findView('Not shared')?->isShared());
    }

    public function testSaveNeedsAValidCsrfToken(): void
    {
        $client = $this->createClientAs('user');
        $values = $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY);

        $client->request('POST', '/en/views/save', ['name' => 'Invalid token', '_token' => 'invalid'] + $values);
        //The #[IsCsrfTokenValid] attribute denies the request
        self::assertTrue($client->getResponse()->isClientError());
        self::assertNull($this->findView('Invalid token'));
    }

    public function testUserWithoutPartAccessCanNotSaveViews(): void
    {
        $client = $this->createClientAs('noread');

        //The user can not see the form, so there is no valid CSRF token for them: the request is denied either way
        $client->request('POST', '/en/views/save', ['name' => 'No access', 'filter' => '{"version":1,"constraints":{}}']);
        self::assertTrue($client->getResponse()->isClientError());
        self::assertNull($this->findView('No access'));
    }

    public function testOwnViewsAreHiddenFromOtherUsers(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('admin', false, 'Private view of the admin');

        $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/en/views');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Private view of the admin', (string) $client->getResponse()->getContent());

        $client->request('GET', '/en/tree/custom_views');
        self::assertStringNotContainsString('Private view of the admin', (string) $client->getResponse()->getContent());
    }

    public function testSharedViewsCanBeOpenedByAllButOnlyChangedWithSharePermission(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('admin', true, 'Shared view of the admin');

        $client->request('GET', '/en/tree/custom_views');
        self::assertStringContainsString('Shared view of the admin', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        //The user can save the filter as a new view of their own, but not update the shared one
        self::assertCount(0, $crawler->filter(self::SAVE_FORM.' button[name="update"]'));

        $values = $crawler->filter(self::SAVE_FORM)->form()->getValues();
        $client->request('POST', '/en/views/save', ['update' => (string) $view->getID()] + $values);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/en/views/'.$view->getID().'/edit');
        self::assertResponseStatusCodeSame(403);

        //Without a CSRF token the request is denied before the permission is checked, but the view must stay in any case
        $client->request('POST', '/en/views/'.$view->getID().'/delete');
        self::assertTrue($client->getResponse()->isClientError());
        self::assertNotNull($this->findView('Shared view of the admin'));
    }

    public function testOwnerUpdatesTheFilterOfTheView(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('user', false, 'To update');

        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts?'.self::FILTER_QUERY);
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter(self::SAVE_FORM.' button[name="update"]')->form());
        self::assertResponseRedirects('/en/view/'.$view->getID().'/parts');

        $view = $this->findView('To update');
        self::assertInstanceOf(CustomView::class, $view);
        //The submitted filter form replaces all constraints of the view
        self::assertEquals(['name' => ['operator' => '=', 'value' => 'Part 1']], $view->getFilter()['constraints']);
    }

    public function testAnElementOfTheViewCanBeRemovedFromTheFilter(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('user', false, 'With category', function (PartFilter $filter): void {
            $filter->category->setOperator('=')->setValue($this->getEntityManager()->find(Category::class, 1));
        });

        //The category is removed in the filter form of the view
        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts?'.self::FILTER_QUERY);
        self::assertResponseIsSuccessful();

        $client->submit($crawler->filter(self::SAVE_FORM.' button[name="update"]')->form());
        self::assertResponseRedirects('/en/view/'.$view->getID().'/parts');
        $view = $this->findView('With category');
        self::assertInstanceOf(CustomView::class, $view);
        self::assertEquals(['name' => ['operator' => '=', 'value' => 'Part 1']], $view->getFilter()['constraints']);
    }

    public function testClearingTheFiltersOfAViewReplacesItsFilter(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('user', false, 'To clear');

        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        //The marker is not cleared with the other fields of the filter form
        self::assertCount(1, $crawler->filter('input[name="replace_view_filter"][data-no-clear]'));
        self::assertArrayHasKey('favorite', $this->getSaveFormFilter($crawler)['constraints']);

        //Clearing all filters does not submit the filter form, but sends the marker
        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts?replace_view_filter=1');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->getSaveFormFilter($crawler)['constraints']);
    }

    public function testConstraintsWithoutPermissionCanNotBeSavedOrApplied(): void
    {
        $client = static::createClient();
        $user = $this->getUser('user');
        $user->getPermissions()->setPermissionValue('projects', 'read', false);
        $this->getEntityManager()->flush();
        $client->loginUser($user);
        $values = $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY);
        $filter = json_encode(['version' => PartFilter::NORMALIZED_VERSION, 'constraints' => [
            'bomName' => ['operator' => '=', 'value' => 'Secret'],
        ]], JSON_THROW_ON_ERROR);

        //The filter form offers the project constraints only to users, who can read projects
        $client->request('POST', '/en/views/save', ['name' => 'Project view', 'filter' => $filter] + $values);
        self::assertNull($this->findView('Project view'));

        //A shared view of a user, who can read projects, is applied without the project constraints
        $view = $this->createView('admin', true, 'Shared project view', static function (PartFilter $filter): void {
            $filter->bomName->setOperator('=')->setValue('Secret');
        });
        $crawler = $client->request('GET', '/en/view/'.$view->getID().'/parts');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('could not be applied', (string) $client->getResponse()->getContent());
        self::assertSame(['favorite'], array_keys($this->getSaveFormFilter($crawler)['constraints']));

        //Users, who can read projects, can save them
        $client->loginUser($this->getUser('admin'));
        $client->request('POST', '/en/views/save', ['name' => 'Project view', 'filter' => $filter]
            + $this->getSaveFormValues($client, '/en/parts?'.self::FILTER_QUERY));
        self::assertInstanceOf(CustomView::class, $this->findView('Project view'));
    }

    public function testOwnerEditsAndDeletesTheirView(): void
    {
        $client = $this->createClientAs('user');
        $view = $this->createView('user', false, 'Old name');
        $id = $view->getID();

        $crawler = $client->request('GET', '/en/views/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        //Users without the share permission can not share their views
        self::assertCount(0, $crawler->filter('input[name="form[shared]"]'));

        $client->submit($crawler->filter('form[name="form"]')->form([
            'form[name]' => 'New name',
            'form[sortColumn]' => 'name',
            'form[sortDirection]' => 'desc',
        ]));
        self::assertResponseRedirects('/en/views');
        self::assertSame(['name', 'desc'], $this->findView('New name')?->getTableOrder());

        $crawler = $client->request('GET', '/en/views');
        $client->submit($crawler->filter('form[action$="/views/'.$id.'/delete"]')->form());
        self::assertResponseRedirects('/en/views');
        self::assertNull($this->findView('New name'));
    }

    public function testDeletingTheOwnerRemovesTheSharedViewsFromTheTree(): void
    {
        $client = $this->createClientAs('admin');
        $owner = (new User())->setName('view_owner');
        $this->getEntityManager()->persist($owner);
        $this->getEntityManager()->flush();
        $this->createView('view_owner', true, 'View of a deleted user');

        $client->request('GET', '/en/tree/custom_views');
        self::assertStringContainsString('View of a deleted user', (string) $client->getResponse()->getContent());

        //The database deletes the views of the user, so no entity listener of the views is called
        $this->getEntityManager()->remove($this->getEntityManager()->find(User::class, $owner->getID()));
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $client->request('GET', '/en/tree/custom_views');
        self::assertStringNotContainsString('View of a deleted user', (string) $client->getResponse()->getContent());
    }

    public function testTheViewsAreADataSourceOfTheSidebar(): void
    {
        $client = $this->createClientAs('user');
        $crawler = $client->request('GET', '/en/parts');
        self::assertCount(1, $crawler->filter('button[data-mode="custom_views"]')->first());

        //Users who can neither save views nor see shared ones do not get the data source
        $client = static::getClient();
        $client->loginUser($this->getUser('noread'));
        $crawler = $client->request('GET', '/en/');
        self::assertCount(0, $crawler->filter('button[data-mode="custom_views"]'));
    }

    public function testTheOverviewOfTheViewsIsLinkedInTheToolsTree(): void
    {
        //The tools tree is cached per user, and the cache is not rolled back with the DB
        static::createClient();
        static::getContainer()->get(TagAwareCacheInterface::class)->invalidateTags(['tree_tools']);

        $client = static::getClient();
        $client->loginUser($this->getUser('user'));
        $client->request('GET', '/en/tree/tools');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"\/en\/views"', (string) $client->getResponse()->getContent());

        //The overview is only offered to users who can read parts
        $client->loginUser($this->getUser('noread'));
        $client->request('GET', '/en/tree/tools');
        self::assertStringNotContainsString('"\/en\/views"', (string) $client->getResponse()->getContent());
    }

    public function testOwnViewsStayInTheSidebarWithoutThePermissionToSaveViews(): void
    {
        $client = static::createClient();
        $this->createView('user', false, 'Saved before');
        $user = $this->getUser('user');
        $user->getPermissions()->setPermissionValue('custom_views', 'create', false);
        $this->getEntityManager()->flush();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/en/parts');
        //The data source is still shown, as the user can still open their view
        self::assertCount(1, $crawler->filter('button[data-mode="custom_views"]')->first());
        //But it can not be saved as view anymore
        self::assertCount(0, $crawler->filter(self::SAVE_FORM));
        $client->request('GET', '/en/tree/custom_views');
        self::assertStringContainsString('Saved before', (string) $client->getResponse()->getContent());
    }
}
