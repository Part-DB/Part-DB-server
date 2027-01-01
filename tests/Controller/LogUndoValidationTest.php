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
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

#[Group("slow")]
#[Group("DB")]
final class LogUndoValidationTest extends WebTestCase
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

    /**
     * @template T of AbstractDBElement
     * @param  T  $element
     * @return T
     */
    private function save(AbstractDBElement $element): AbstractDBElement
    {
        $this->em()->persist($element);
        $this->em()->flush();

        return $element;
    }

    /**
     * @param  class-string<AbstractLogEntry>  $type
     */
    private function lastLog(AbstractDBElement|int $element, LogTargetType $target, string $type = ElementEditedLogEntry::class): int
    {
        return $this->em()->getRepository($type)->findOneBy(
            ['target_type' => $target, 'target_id' => is_int($element) ? $element : $element->getID()], ['id' => 'DESC'])->getID();
    }

    private function preview(int $log, string $mode = 'undo'): Crawler
    {
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $this->client->request('GET', '/en/log/undo', [$mode => $log, 'redirect_back' => '/en/']);
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        return $crawler;
    }

    private function assertBlocked(Crawler $crawler, int $log, string $message, string $mode = 'undo'): void
    {
        self::assertStringContainsString($message, $crawler->filter('.alert-danger')->text());
        $form = $crawler->filter('form[action$="/log/undo"]');
        self::assertCount(0, $form->filter('button'));

        //It must not be possible to skip the preview
        $this->client->request('POST', '/en/log/undo', [$mode => $log, 'redirect_back' => '/en/',
            '_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertSame(['warning' => ['log.undo.invalid_state']], $this->flashes());
        $this->em()->clear();
    }

    private function confirm(Crawler $crawler): void
    {
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());
        self::assertArrayHasKey('success', $this->flashes());
        $this->em()->clear();
    }

    /**
     * @return array<string, string[]>
     */
    private function flashes(): array
    {
        return $this->client->getRequest()->getSession()->getFlashBag()->all();
    }

    private function changeAdmin(\Closure $change): int
    {
        $admin = $this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $change($admin);
        $this->em()->flush();

        return $admin->getID();
    }

    #[TestWith(['undo'])]
    #[TestWith(['revert'])]
    public function testUserCanNotLockOutThemselves(string $mode): void
    {
        $this->changeAdmin(static fn(User $user) => $user->getPermissions()->setPermissionValue('users', 'edit_permissions', false));
        //Reverting restores the state before the timestamp, which only has a precision of one second
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :time')
            ->setParameter('time', new \DateTimeImmutable('-1 hour'), 'datetime_immutable')->execute();
        $id = $this->changeAdmin(static fn(User $user) => $user->getPermissions()->setPermissionValue('users', 'edit_permissions', true));
        $log = $this->lastLog($id, LogTargetType::USER);

        $this->assertBlocked($this->preview($log, $mode), $log, 'lose your own permission', $mode);

        self::assertTrue($this->em()->find(User::class, $id)->getPermissions()->getPermissionValue('users', 'edit_permissions'));
    }

    public function testUserCanNotDisableThemselves(): void
    {
        $this->changeAdmin(static fn(User $user) => $user->setDisabled(true));
        $id = $this->changeAdmin(static fn(User $user) => $user->setDisabled(false));
        $log = $this->lastLog($id, LogTargetType::USER);

        $this->assertBlocked($this->preview($log), $log, 'lose your own permission');

        self::assertFalse($this->em()->find(User::class, $id)->isDisabled());
    }

    public function testOtherChangesOfOwnUserAreAllowed(): void
    {
        $this->changeAdmin(static fn(User $user) => $user->setDepartment('Old'));
        $id = $this->changeAdmin(static fn(User $user) => $user->setDepartment('New'));

        $this->confirm($this->preview($this->lastLog($id, LogTargetType::USER)));

        self::assertSame('Old', $this->em()->find(User::class, $id)->getDepartment());
    }

    public function testRenamingToUsedNameIsBlocked(): void
    {
        $category = $this->save((new Category())->setName('Undo old'));
        $this->save($category->setName('Undo new'));
        $this->save((new Category())->setName('Undo old'));
        $log = $this->lastLog($category, LogTargetType::CATEGORY);

        $this->assertBlocked($this->preview($log), $log, 'already exists');

        self::assertSame('Undo new', $this->em()->find(Category::class, $category->getID())->getName());
    }

    public function testUndeletingElementWithUsedNameIsBlocked(): void
    {
        $category = $this->save((new Category())->setName('Undo old'));
        $id = $category->getID();
        $this->em()->remove($category);
        $this->em()->flush();
        $this->save((new Category())->setName('Undo old'));
        $log = $this->lastLog($id, LogTargetType::CATEGORY, ElementDeletedLogEntry::class);

        $this->assertBlocked($this->preview($log), $log, 'Undo old');

        self::assertNull($this->em()->find(Category::class, $id));
    }

    public function testUsedIPNIsBlocked(): void
    {
        $category = $this->em()->find(Category::class, 1);
        $part = $this->save((new Part())->setName('A')->setCategory($category)->setIpn('undo-ipn'));
        $this->save($part->setIpn(null));
        $this->save((new Part())->setName('B')->setCategory($category)->setIpn('undo-ipn'));
        $log = $this->lastLog($part, LogTargetType::PART);

        $this->assertBlocked($this->preview($log), $log, 'A');

        self::assertNull($this->em()->find(Part::class, $part->getID())->getIpn());
    }

    public function testOtherViolationsAreOnlyWarnings(): void
    {
        $old = $this->save((new Category())->setName('Undo old'));
        $part = $this->save((new Part())->setName('Part')->setCategory($old));
        $this->save($part->setCategory($this->em()->find(Category::class, 1)));
        $log = $this->lastLog($part, LogTargetType::PART);
        $this->save($old->setNotSelectable(true));

        $crawler = $this->preview($log);

        self::assertSelectorNotExists('.alert-danger');
        self::assertStringContainsString('Part', $crawler->filter('.alert-warning li')->text());
        $this->confirm($crawler);
        self::assertSame($old->getID(), $this->em()->find(Part::class, $part->getID())->getCategory()->getID());
    }

    public function testProblemsOfUnchangedFieldsAreIgnored(): void
    {
        $category = $this->save((new Category())->setName('Undo old'));
        $part = $this->save((new Part())->setName('Part')->setCategory($category)->setComment('Old'));
        $this->save($part->setComment('New'));
        $this->save($category->setNotSelectable(true)->setPartnameRegex('/^X/'));

        $crawler = $this->preview($this->lastLog($part, LogTargetType::PART));

        self::assertCount(0, $crawler->filter('.alert'));
        $this->confirm($crawler);
    }

    /**
     * The database still contains the current names while the undo is checked.
     */
    public function testRequestThatSwappedNamesCanBeUndone(): void
    {
        $a = $this->save((new Category())->setName('Undo A'));
        $b = $this->save((new Category())->setName('Undo B'));
        $last = (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();
        $a->setName('Undo B');
        $b->setName('Undo A');
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.request_id = :request, l.access_method = :method WHERE l.id > :id')
            ->setParameter('request', Uuid::v7(), 'uuid')->setParameter('method', AccessMethod::WEB)->setParameter('id', $last)->execute();
        $log = $this->lastLog($a, LogTargetType::CATEGORY);
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $crawler = $this->client->request('GET', '/en/log/undo_request', ['entry' => $log, 'redirect_back' => '/en/']);
        self::assertCount(0, $crawler->filter('.alert'));
        $this->client->submit($crawler->filter('form[action$="/log/undo_request"] button')->form());

        self::assertSame(['success' => ['log.undo.request.success']], $this->flashes());
        $this->em()->clear();
        self::assertSame(['Undo A', 'Undo B'], [$this->em()->find(Category::class, $a->getID())->getName(),
            $this->em()->find(Category::class, $b->getID())->getName()]);
    }

    public function testRequestCreatingDuplicatesAmongItsOwnChangesIsBlocked(): void
    {
        $p = $this->save((new Category())->setName('Undo P'));
        $q = $this->save((new Category())->setName('Undo Q'));
        $x = $this->save((new Category())->setName('Undo X')->setParent($p));
        $y = $this->save((new Category())->setName('Undo Y')->setParent($p));
        $last = (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();
        $x->setName('Undo Z');
        $y->setParent($q);
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.request_id = :request, l.access_method = :method WHERE l.id > :id')
            ->setParameter('request', Uuid::v7(), 'uuid')->setParameter('method', AccessMethod::WEB)->setParameter('id', $last)->execute();
        $log = $this->lastLog($x, LogTargetType::CATEGORY);
        //Later, the moved category gets the old name of the other one. Undoing the request would move it back below the same parent.
        $y->setName('Undo X');
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $crawler = $this->client->request('GET', '/en/log/undo_request', ['entry' => $log, 'redirect_back' => '/en/']);

        self::assertStringContainsString('already exists', $crawler->filter('.alert-danger')->text());
        self::assertCount(0, $crawler->filter('form[action$="/log/undo_request"] button'));
    }

    public function testUndoIsRefusedIfTheElementChangedAfterThePreview(): void
    {
        $category = $this->save((new Category())->setName('Undo old'));
        $this->save($category->setName('Undo new'));
        $log = $this->lastLog($category, LogTargetType::CATEGORY);
        $crawler = $this->preview($log);
        $form = $crawler->filter('form[action$="/log/undo"]');

        //Someone else changes the element, before the user confirms
        $category = $this->em()->find(Category::class, $category->getID());
        $this->save($category->setName('Undo newest'));
        $this->em()->clear();

        $this->client->request('POST', '/en/log/undo', ['undo' => $log, 'redirect_back' => '/en/',
            '_token' => $form->filter('input[name="_token"]')->attr('value'), 'hash' => $form->filter('input[name="hash"]')->attr('value')]);

        self::assertResponseRedirects();
        self::assertSame(['warning' => ['log.undo.request.preview_outdated']], $this->flashes());
        $this->em()->clear();
        self::assertSame('Undo newest', $this->em()->find(Category::class, $category->getID())->getName());
    }
}
