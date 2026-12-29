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

namespace App\Tests\Controller\AdminPages;

use App\DataFixtures\APITokenFixtures;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\PermissionData;
use App\Entity\UserSystem\User;
use App\Security\SamlUserFactory;
use App\Services\UserSystem\PermissionManager;
use App\Services\UserSystem\PermissionPresetsHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Tests the special logic of the admin pages of users and groups
 */
final class UserManagementTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function user(string $name): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    /**
     * Logs in a user who only has the given permissions
     */
    private function loginWithPermissions(string ...$permissions): User
    {
        $user = $this->user('noread');
        foreach ($permissions as $permission) {
            self::getContainer()->get(PermissionManager::class)->setPermission($user, ...[...explode('.', $permission), true]);
        }
        $this->em()->flush();
        $this->client->loginUser($user);

        return $user;
    }

    private function delete(Crawler $page, bool $recursive = false): void
    {
        $form = $page->filter('input[name="_method"][value="DELETE"]')->first()->closest('form');
        $this->client->request('POST', $form->attr('action'), [
            '_method' => 'DELETE',
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
        ] + ($recursive ? ['delete_recursive' => '1'] : []));
    }

    public function testUserCanBeEditedWithoutPermissionToEditPermissions(): void
    {
        $this->loginWithPermissions('users.read', 'users.edit_infos');
        $crawler = $this->client->request('GET', '/en/user/'.$this->user('user')->getID().'/edit');
        $this->client->submit($crawler->filter('form[name="user_admin_form"]')->form(['user_admin_form[first_name]' => 'Changed']));

        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame('Changed', $this->user('user')->getFirstName());
    }

    public function testGroupCanBeCreatedWithoutPermissionToEditUsers(): void
    {
        $this->loginWithPermissions('groups.read', 'groups.create', 'groups.edit');
        $crawler = $this->client->request('GET', '/en/group/new');
        $this->client->submit($crawler->filter('form[name="group_admin_form"]')->form(['group_admin_form[name]' => 'New group']));

        self::assertResponseRedirects();
        self::assertNotNull($this->em()->getRepository(Group::class)->findOneBy(['name' => 'New group']));
    }

    public static function ownPermissionsProvider(): \Iterator
    {
        yield 'permission of user' => ['user', '[permissions][system][users][edit_permissions]', 'false'];
        yield 'group of user' => ['user', '[group]', ''];
        yield 'permission of group' => ['group', '[permissions][system][users][edit_permissions]', 'false'];
    }

    #[DataProvider('ownPermissionsProvider')]
    public function testUserCanNotLockOutItself(string $type, string $field, string $value): void
    {
        $admin = $this->user('admin');
        $this->client->loginUser($admin);
        $url = '/en/'.$type.'/'.($type === 'user' ? $admin : $admin->getGroup())->getID().'/edit';

        $form = $this->client->request('GET', $url)->filter('form[name="'.$type.'_admin_form"]')->form();
        $input = $form[$type.'_admin_form'.$field];
        if ($input instanceof ChoiceFormField) {
            $input->disableValidation();
        }
        $input->setValue($value);
        $this->client->submit($form);

        $this->assertAdminCanEditPermissions();
    }

    #[DataProvider('typeProvider')]
    public function testUserCanNotLockOutItselfWithPreset(string $type): void
    {
        $admin = $this->user('admin');
        $this->client->loginUser($admin);
        $url = '/en/'.$type.'/'.($type === 'user' ? $admin : $admin->getGroup())->getID().'/edit';

        $this->applyPreset($type, $url, PermissionPresetsHelper::PRESET_ALL_FORBID);
        $this->assertAdminCanEditPermissions();

        $this->applyPreset($type, $url, 'unknown');
        self::assertResponseStatusCodeSame(400);

        //Harmless presets can still be used
        $this->applyPreset($type, $url, PermissionPresetsHelper::PRESET_ADMIN);
        self::assertResponseRedirects();
        $this->assertAdminCanEditPermissions();
        $holder = $type === 'user' ? $this->user('admin') : $this->user('admin')->getGroup();
        self::assertNull($holder->getPermissions()->getPermissionValue('system', 'delete_logs'));
        self::assertTrue($holder->getPermissions()->getPermissionValue('users', 'edit_permissions'));
    }

    public static function typeProvider(): \Iterator
    {
        yield ['user'];
        yield ['group'];
    }

    private function applyPreset(string $type, string $url, string $preset): void
    {
        $token = $this->client->request('GET', $url)->filter('form[name="'.$type.'_admin_form"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $token, 'permission_preset' => $preset]);
    }

    private function assertAdminCanEditPermissions(): void
    {
        $this->em()->clear();
        self::assertTrue(self::getContainer()->get(PermissionManager::class)->inherit($this->user('admin'), 'users', 'edit_permissions'));
    }

    public function testGroupsWithUsersInSubgroupsCanNotBeDeleted(): void
    {
        $parent = (new Group())->setName('Parent');
        $child = (new Group())->setName('Child')->setParent($parent);
        $this->em()->persist($parent);
        $this->em()->persist($child);
        $this->user('user')->setGroup($child);
        $this->em()->flush();
        $url = '/en/group/'.$parent->getID().'/edit';

        $this->client->loginUser($this->user('admin'));
        $this->delete($this->client->request('GET', $url), true);
        self::assertResponseRedirects($url);

        $this->user('user')->setGroup(null);
        $this->em()->flush();
        $this->delete($this->client->request('GET', $url), true);
        self::assertResponseRedirects('/en/group/new');
        self::assertNull($this->em()->getRepository(Group::class)->findOneBy(['name' => 'Child']));
    }

    public function testImportJobsAreDeletedWithUser(): void
    {
        $user = $this->user('user');
        $job = (new BulkInfoProviderImportJob())->setName('Job')->setCreatedBy($user);
        $job->addPart($this->em()->getRepository(Part::class)->findOneBy([]));
        $this->em()->persist($job);
        $this->em()->flush();
        $parts = $this->em()->getRepository(Part::class)->count([]);

        $this->client->loginUser($this->user('admin'));
        $this->delete($this->client->request('GET', '/en/user/'.$user->getID().'/edit'));

        self::assertResponseRedirects('/en/user/new');
        self::assertSame(0, $this->em()->getRepository(BulkInfoProviderImportJob::class)->count([]));
        self::assertSame($parts, $this->em()->getRepository(Part::class)->count([]));
    }

    public static function passwordChangeProvider(): \Iterator
    {
        yield 'forced by default' => [false, false, true];
        yield 'explicitly unticked' => [true, false, false];
        yield 'kept' => [true, true, true];
    }

    #[DataProvider('passwordChangeProvider')]
    public function testPasswordChangeNeeded(bool $before, bool $ticked, bool $expected): void
    {
        $this->user('user')->setNeedPwChange($before);
        $this->em()->flush();
        $this->client->loginUser($this->user('admin'));

        $form = $this->client->request('GET', '/en/user/'.$this->user('user')->getID().'/edit')->filter('form[name="user_admin_form"]')->form();
        $form['user_admin_form[new_password][first]'] = 'new password';
        $form['user_admin_form[new_password][second]'] = 'new password';
        $ticked ? $form['user_admin_form[need_pw_change]']->tick() : $form['user_admin_form[need_pw_change]']->untick();
        $this->client->submit($form);

        $this->em()->clear();
        self::assertSame($expected, $this->user('user')->isNeedPwChange());
    }

    public function testEmptyPasswordIsRejected(): void
    {
        $user = $this->user('user');
        $password = $user->getPassword();
        $this->client->loginUser($user);

        $form = $this->client->request('GET', '/en/user/settings')->filter('input[name="form[old_password]"]')->closest('form');
        $this->client->submit($form->form(['form[old_password]' => 'test']));

        self::assertResponseIsUnprocessable();
        $this->em()->clear();
        self::assertSame($password, $this->user('user')->getPassword());
    }

    public function testSamlUserIsNotForcedToChangeCredentials(): void
    {
        $user = $this->user('user')->setNeedPwChange(true);
        $user->getGroup()->setEnforce2FA(true);
        $this->em()->flush();
        $this->client->loginUser($user);
        $this->client->request('GET', '/en/parts');
        self::assertResponseRedirects();

        $this->user('user')->setSamlUser(true)->setPassword(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER);
        $this->em()->flush();
        $this->client->loginUser($this->user('user'));
        $this->client->request('GET', '/en/parts');
        self::assertResponseIsSuccessful();
    }

    public function testPermissionsOfGroupAreUpgradedForUpToDateUsers(): void
    {
        $user = $this->user('user');
        self::assertSame(PermissionData::CURRENT_SCHEMA_VERSION, $user->getPermissions()->getSchemaVersion());
        //groups is a reserved word in MySQL, and the databases quote it differently
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE '.$connection->quoteSingleIdentifier('groups').' SET permissions_data = ? WHERE id = ?', [
            json_encode(['$ver' => 3, 'parts' => ['read' => true, 'edit' => true], 'parts_stock' => ['withdraw' => true]], JSON_THROW_ON_ERROR),
            $user->getGroup()->getID(),
        ]);
        $this->em()->clear();

        $this->client->loginUser($this->user('user'));
        $this->client->request('GET', '/en/parts');

        $this->em()->clear();
        $permissions = $this->user('user')->getGroup()->getPermissions();
        self::assertSame(PermissionData::CURRENT_SCHEMA_VERSION, $permissions->getSchemaVersion());
        self::assertTrue($permissions->getPermissionValue('tags', 'read'));
        self::assertTrue($permissions->getPermissionValue('parts_stock', 'reserve'));
    }

    /**
     * The changes of the permissions are saved in the same request, this must not save the not yet validated API data too
     */
    public function testPermissionUpgradeDoesNotSaveInvalidApiData(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE users SET permissions_data = ? WHERE name = ?', ['{"$ver": 3}', 'admin']);
        $category = $this->em()->getRepository(Category::class)->findOneBy([]);

        $this->client->request('PATCH', '/api/categories/'.$category->getID(), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_ADMIN,
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], content: json_encode(['name' => ''], JSON_THROW_ON_ERROR));

        self::assertResponseIsUnprocessable();
        $this->em()->clear();
        self::assertNotSame('', $this->em()->find(Category::class, $category->getID())->getName());
        self::assertSame(PermissionData::CURRENT_SCHEMA_VERSION, $this->user('admin')->getPermissions()->getSchemaVersion());
    }

    /**
     * The browser uses the first submit button of a form, when the user presses enter in an input field. This must not
     * trigger one of the special actions.
     */
    #[DataProvider('typeProvider')]
    public function testFirstSubmitButtonSavesTheForm(string $type): void
    {
        $user = $this->user('admin');
        $user->setBackupCodes(['test']);
        $this->em()->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/en/'.$type.'/'.($type === 'user' ? $user : $user->getGroup())->getID().'/edit');
        self::assertResponseIsSuccessful();

        $buttons = $crawler->filter('form[name="'.$type.'_admin_form"]')->filter('button[type="submit"], input[type="submit"]');
        self::assertSame($type.'_admin_form[save]', $buttons->first()->attr('name'));
        self::assertNull($buttons->first()->attr('disabled'));
    }

    public function testResettingTwoFactorAuthenticationNeedsConfirmation(): void
    {
        $user = $this->user('user');
        $user->setBackupCodes(['test']);
        $this->em()->flush();
        $this->client->loginUser($this->user('admin'));

        $button = $this->client->request('GET', '/en/user/'.$user->getID().'/edit')->filter('[name="reset_2fa"]');
        self::assertNull($button->attr('disabled'));

        //The action must exist in the controller, otherwise the form is submitted without asking the user
        self::assertSame('elements--delete-btn#click', $button->attr('data-action'));
        self::assertStringContainsString('click(event)',
            file_get_contents(__DIR__.'/../../../assets/controllers/elements/delete_btn_controller.js'));
    }
}
