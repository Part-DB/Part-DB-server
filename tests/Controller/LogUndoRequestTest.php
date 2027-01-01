<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Contracts\LogWithEventUndoInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parameters\CategoryParameter;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Tag;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\RequestUndoHandler;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\Misc\ConsoleInfoHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

#[Group("slow")]
#[Group("DB")]
final class LogUndoRequestTest extends WebTestCase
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

    private function lastLogId(): int
    {
        return (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();
    }

    /**
     * Runs the operation, and marks its log entries as created by a single request of the web interface.
     * @return int The ID of a log entry of the request
     */
    private function asRequest(callable $operation, AccessMethod $method = AccessMethod::WEB): int
    {
        $last_id = $this->lastLogId();
        $operation();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.request_id = :request, l.access_method = :method WHERE l.id > :id')
            ->setParameter('request', Uuid::v7(), 'uuid')
            ->setParameter('method', $method)
            ->setParameter('id', $last_id)
            ->execute();
        $this->em()->clear();

        return (int) $this->em()->createQuery('SELECT MIN(l.id) FROM '.AbstractLogEntry::class.' l WHERE l.id > :id AND l.target_id > 0')
            ->setParameter('id', $last_id)->getSingleScalarResult();
    }

    /**
     * @template T of object
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function find(string $class, int $id): ?object
    {
        return $this->em()->find($class, $id);
    }

    private function newPart(string $name, ?Category $category = null): Part
    {
        $part = (new Part())->setName($name)->setCategory($category ?? $this->find(Category::class, 1));
        $this->em()->persist($part);

        return $part;
    }

    private function createPart(string $name = 'Part'): int
    {
        $id = 0;
        $this->asRequest(function () use ($name, &$id): void {
            $part = $this->newPart($name);
            $this->em()->flush();
            $id = $part->getID();
        });

        return $id;
    }

    private function preview(int $entry, string $user = 'admin'): Crawler
    {
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => $user]));
        $crawler = $this->client->request('GET', '/en/log/undo_request', ['entry' => $entry, 'redirect_back' => '/en/']);
        $this->em()->clear();

        return $crawler;
    }

    /**
     * @return array<string, string[]>
     */
    private function flashes(): array
    {
        return $this->client->getRequest()->getSession()->getFlashBag()->all();
    }

    private function confirm(Crawler $crawler): void
    {
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/log/undo_request"]');
        self::assertCount(1, $form->filter('button'), 'There is nothing to undo');
        $this->client->request('POST', '/en/log/undo_request', [
            'entry' => $form->filter('button')->attr('value'),
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'hash' => $form->filter('input[name="hash"]')->attr('value'),
            'redirect_back' => '/en/',
        ]);
        self::assertResponseRedirects();
        $this->em()->clear();
    }

    /**
     * Undoes the request, and checks that only changes with the given reasons were skipped.
     * @param  string[]  $skipped
     */
    private function undo(int $entry, array $skipped = []): void
    {
        $crawler = $this->preview($entry);
        self::assertResponseIsSuccessful();
        $this->assertSkipped($skipped, $crawler);
        $this->confirm($crawler);
        self::assertSame(['success' => ['log.undo.request.success']], $this->flashes());
    }

    /**
     * @param  string[]  $expected
     */
    private function assertSkipped(array $expected, Crawler $crawler): void
    {
        $translator = self::getContainer()->get('translator');
        $items = $crawler->filter('.fa-forward')->count() === 0 ? []
            : $crawler->filter('h5:has(.fa-forward) + ul > li')->each(static fn(Crawler $item): string => $item->text());
        self::assertCount(count($expected), $items, implode("\n", $items));
        foreach ($expected as $reason) {
            self::assertStringContainsString($translator->trans('log.undo.request.skipped.'.$reason, locale: 'en'), implode("\n", $items));
        }
    }

    private function assertRefused(int $entry, string $message, string $user = 'admin'): void
    {
        $this->preview($entry, $user);
        self::assertResponseRedirects();
        self::assertSame(['warning' => [$message]], $this->flashes());
    }

    public function testEditsAreUndone(): void
    {
        [$a, $b] = [$this->createPart('A'), $this->createPart('B')];
        $entry = $this->asRequest(function () use ($a, $b): void {
            $this->find(Part::class, $a)->setName('A1');
            $this->find(Part::class, $b)->setName('B1');
            $this->em()->flush();
            $this->find(Part::class, $a)->setName('A2')->setComment('Comment');
            $this->em()->flush();
        });
        $logs = $this->lastLogId();

        $crawler = $this->preview($entry);
        self::assertStringContainsString('"A2" "A"', $crawler->filter('table')->text());
        self::assertSame('A2', $this->find(Part::class, $a)->getName());
        self::assertSame($logs, $this->lastLogId());

        $this->undo($entry);
        self::assertSame(['A', '', 'B'], [$this->find(Part::class, $a)->getName(), $this->find(Part::class, $a)->getComment(), $this->find(Part::class, $b)->getName()]);
    }

    /**
     * Every new log entry must refer to the change it undoes, and not only to the entry that was used to start the undo.
     */
    public function testNewEntriesReferToTheUndoneOnes(): void
    {
        [$edited, $deleted] = [$this->createPart('Edited'), $this->createPart('Deleted')];
        $lot = 0;
        $start = $this->asRequest(function () use ($edited, $deleted, &$lot): void {
            $part = $this->find(Part::class, $edited)->setName('Changed')->addPartLot($new = new PartLot());
            $part->setComment('Comment');
            $this->em()->remove($this->find(Part::class, $deleted));
            $this->em()->flush();
            $lot = $new->getID();
        });
        $id = fn (string $type, LogTargetType $target, int $target_id): ?int => $this->em()->getRepository($type)
            ->findOneBy(['target_type' => $target, 'target_id' => $target_id], ['id' => 'DESC'])?->getID();
        $edit = $id(ElementEditedLogEntry::class, LogTargetType::PART, $edited);
        $deletion = $id(ElementDeletedLogEntry::class, LogTargetType::PART, $deleted);
        $creation = $id(ElementCreatedLogEntry::class, LogTargetType::PART_LOT, $lot);
        self::assertCount(3, array_unique([$edit, $deletion, $creation]));

        $last = $this->lastLogId();
        $this->undo($start);

        $undone = [];
        foreach ($this->em()->createQuery('SELECT l FROM '.AbstractLogEntry::class.' l WHERE l.id > :id')->setParameter('id', $last)->getResult() as $log) {
            if ($log instanceof LogWithEventUndoInterface && $log->isUndoEvent()) {
                $undone[(new \ReflectionClass($log))->getShortName().' '.$log->getTargetType()->name] = $log->getUndoEventID();
            }
        }
        ksort($undone);
        self::assertSame([
            'CollectionElementDeleted PART' => $creation,
            'ElementCreatedLogEntry PART' => $deletion,
            'ElementDeletedLogEntry PART_LOT' => $creation,
            'ElementEditedLogEntry PART' => $edit,
        ], $undone);
    }

    /**
     * All log entries created by the tests are normally marked as console entries, which have no user.
     */
    public function testUserIsLoggedInWebInterface(): void
    {
        $part = $this->createPart('A');
        $entry = $this->asRequest(function () use ($part): void {
            $this->find(Part::class, $part)->setName('A1');
            $this->em()->flush();
        });
        $crawler = $this->preview($entry);
        $logs = $this->lastLogId();

        //The replaced service must be kept for the request
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        $console_info = $this->createStub(ConsoleInfoHelper::class);
        $console_info->method('isCLI')->willReturn(false);
        self::getContainer()->set(ConsoleInfoHelper::class, $console_info);
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $this->confirm($crawler);

        self::assertSame(['success' => ['log.undo.request.success']], $this->flashes());
        self::assertSame('A', $this->find(Part::class, $part)->getName());
        $log = $this->em()->getRepository(AbstractLogEntry::class)->findOneBy(['id' => $logs + 1]);
        self::assertSame('admin', $log?->getUser()?->getUsername());
    }

    /**
     * An import creates new categories, and parts in them.
     */
    public function testCreatedElementsAreDeletedAndCanBeRestored(): void
    {
        $existing = $this->createPart('Existing');
        $ids = [];
        $entry = $this->asRequest(function () use ($existing, &$ids): void {
            $parent = (new Category())->setName('Parent');
            $child = (new Category())->setName('Child')->setParent($parent);
            $this->em()->persist($parent);
            $this->em()->persist($child);
            $part = $this->newPart('New', $child)->setTags('undo-request-tag');
            $part->addPartLot((new PartLot())->setAmount(5));
            $part->addParameter((new PartParameter())->setName('Parameter'));
            $this->find(Part::class, $existing)->setCategory($child);
            $this->em()->flush();
            $ids = [[Category::class, $parent->getID()], [Category::class, $child->getID()], [Part::class, $part->getID()],
                [PartLot::class, $part->getPartLots()->first()->getID()], [PartParameter::class, $part->getParameters()->first()->getID()],
                [Tag::class, $part->getTagEntities()->first()->getID()]];
        });

        $undo = $this->asRequest(fn() => $this->undo($entry));
        foreach ($ids as [$class, $id]) {
            self::assertNull($this->find($class, $id), $class);
        }
        self::assertSame(1, $this->find(Part::class, $existing)->getCategory()->getID());

        //Undoing the undo restores everything
        $this->undo($undo);
        foreach ($ids as [$class, $id]) {
            self::assertNotNull($this->find($class, $id), $class);
        }
        $part = $this->find(Part::class, $ids[2][1]);
        self::assertSame($ids[1][1], $part->getCategory()->getID());
        self::assertSame($ids[0][1], $part->getCategory()->getParent()->getID());
        self::assertSame($ids[5][1], $part->getTagEntities()->first()->getID());
        self::assertSame(5.0, $part->getPartLots()->first()->getAmount());
        self::assertSame($ids[1][1], $this->find(Part::class, $existing)->getCategory()->getID());
    }

    public function testDeletedElementsAreRestored(): void
    {
        $existing = $this->createPart('Existing');
        $ids = [];
        $this->asRequest(function () use ($existing, &$ids): void {
            $category = (new Category())->setName('Category');
            $footprint = (new Footprint())->setName('Footprint');
            $this->em()->persist($category);
            $this->em()->persist($footprint);
            $attachment = (new PartAttachment())->setName('Attachment')->setURL('https://example.com/a.pdf')
                ->setAttachmentType($this->find(AttachmentType::class, 1));
            $part = $this->newPart('Deleted', $category)->setFootprint($footprint)->addPartLot((new PartLot())->setAmount(3));
            $part->addAttachment($attachment);
            $this->find(Part::class, $existing)->setFootprint($footprint);
            $this->em()->flush();
            $ids = [$category->getID(), $footprint->getID(), $part->getID(), $attachment->getID()];
        });
        $entry = $this->asRequest(function () use ($existing, $ids): void {
            $this->find(Part::class, $existing)->setFootprint(null);
            $this->em()->remove($this->find(Part::class, $ids[2]));
            $this->em()->flush();
            $this->em()->remove($this->find(Category::class, $ids[0]));
            $this->em()->remove($this->find(Footprint::class, $ids[1]));
            $this->em()->flush();
        });

        $this->undo($entry);

        $part = $this->find(Part::class, $ids[2]);
        self::assertSame([$ids[0], $ids[1]], [$part?->getCategory()->getID(), $part?->getFootprint()?->getID()]);
        self::assertSame(3.0, $part->getPartLots()->first()->getAmount());
        self::assertSame($ids[3], $part->getAttachments()->first()->getID());
        self::assertSame($ids[1], $this->find(Part::class, $existing)->getFootprint()?->getID());
    }

    public function testAutomaticallyDeletedTagIsRestored(): void
    {
        $id = $this->createPart();
        $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setTags('undo-request-tag');
            $this->em()->flush();
        });
        $tag = $this->find(Part::class, $id)->getTagEntities()->first()->getID();
        $entry = $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setTags('');
            $this->em()->flush();
        });
        self::assertNull($this->find(Tag::class, $tag));

        $this->undo($entry);

        self::assertSame($tag, $this->find(Part::class, $id)->getTagEntities()->first()->getID());
    }

    /**
     * Another request edits a field between two edits of the undone request.
     */
    public function testChangeBetweenTwoEditsOfTheRequestIsKept(): void
    {
        $id = $this->createPart('Old');
        $start = $this->lastLogId();
        $this->find(Part::class, $id)->setName('A');
        $this->em()->flush();
        $before_other = $this->lastLogId();

        $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setName('B');
            $this->em()->flush();
        });
        $after_other = $this->lastLogId();

        $this->find(Part::class, $id)->setComment('Bulk');
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.request_id = :request, l.access_method = :method WHERE l.id > :start AND (l.id <= :before OR l.id > :after)')
            ->setParameter('request', Uuid::v7(), 'uuid')
            ->setParameter('method', AccessMethod::WEB)
            ->setParameter('start', $start)->setParameter('before', $before_other)->setParameter('after', $after_other)
            ->execute();
        $this->em()->clear();
        $entry = (int) $this->em()->createQuery('SELECT MIN(l.id) FROM '.AbstractLogEntry::class.' l WHERE l.id > :id AND l.target_id > 0')
            ->setParameter('id', $start)->getSingleScalarResult();

        $this->undo($entry, ['changed_later']);

        self::assertSame(['B', ''], [$this->find(Part::class, $id)->getName(), $this->find(Part::class, $id)->getComment()]);
    }

    public function testNewerChangesAreKept(): void
    {
        [$changed, $deleted, $other] = [$this->createPart('A'), $this->createPart('B'), $this->createPart('C')];
        $entry = $this->asRequest(function () use ($changed, $deleted, $other): void {
            foreach ([$changed, $deleted, $other] as $id) {
                $this->find(Part::class, $id)->setName('Bulk')->setComment('Bulk');
            }
            $this->em()->flush();
        });
        $this->asRequest(function () use ($changed, $deleted): void {
            $this->find(Part::class, $changed)->setName('Newer');
            $this->em()->remove($this->find(Part::class, $deleted));
            $this->em()->flush();
        });

        $this->undo($entry, ['changed_later', 'deleted_later']);

        self::assertSame(['Newer', ''], [$this->find(Part::class, $changed)->getName(), $this->find(Part::class, $changed)->getComment()]);
        self::assertNull($this->find(Part::class, $deleted));
        self::assertSame('C', $this->find(Part::class, $other)->getName());
    }

    public function testRequestsCanBeUndoneOneAfterAnother(): void
    {
        $id = 0;
        $create = $this->asRequest(function () use (&$id): void {
            $part = $this->newPart('Created');
            $this->em()->flush();
            $id = $part->getID();
        });
        $edits = [];
        foreach (['First', 'Second'] as $name) {
            $edits[] = $this->asRequest(function () use ($id, $name): void {
                $this->find(Part::class, $id)->setName($name)->setMinAmount(strlen($name))->setCategory($this->find(Category::class, $name === 'First' ? 2 : 3));
                $this->em()->flush();
            });
        }

        $this->asRequest(fn() => $this->undo($edits[1]));
        self::assertSame('First', $this->find(Part::class, $id)->getName());
        $this->asRequest(fn() => $this->undo($edits[0]));
        self::assertSame(['Created', 1], [$this->find(Part::class, $id)->getName(), $this->find(Part::class, $id)->getCategory()->getID()]);
        $this->undo($create);
        self::assertNull($this->find(Part::class, $id));
    }

    public function testCreatedElementsInUseAreKept(): void
    {
        $ids = [];
        $entry = $this->asRequest(function () use (&$ids): void {
            $used = (new Category())->setName('Used');
            $unused = (new Category())->setName('Unused');
            $this->em()->persist($used);
            $this->em()->persist($unused);
            $changed = $this->newPart('Changed');
            $changed->addPartLot(new PartLot());
            $this->em()->flush();
            $ids = [$used->getID(), $unused->getID(), $changed->getID()];
        });
        $this->asRequest(function () use ($ids): void {
            $this->newPart('Later', $this->find(Category::class, $ids[0]));
            $this->find(Part::class, $ids[2])->setComment('Later');
            $this->em()->flush();
        });

        $this->undo($entry, ['in_use', 'element_changed_later', 'owner_kept']);

        self::assertNotNull($this->find(Category::class, $ids[0]));
        self::assertNull($this->find(Category::class, $ids[1]));
        self::assertCount(1, $this->find(Part::class, $ids[2])->getPartLots());
    }

    public function testElementsWithMissingDependencyAreSkipped(): void
    {
        $ids = [];
        $this->asRequest(function () use (&$ids): void {
            $category = (new Category())->setName('Category');
            $this->em()->persist($category);
            $parts = [$this->newPart('A', $category), $this->newPart('B')];
            $this->em()->flush();
            $ids = [$category->getID(), $parts[0]->getID(), $parts[1]->getID()];
        });
        $entry = $this->asRequest(function () use ($ids): void {
            $this->em()->remove($this->find(Part::class, $ids[1]));
            $this->em()->remove($this->find(Part::class, $ids[2]));
            $this->em()->flush();
        });
        $this->asRequest(function () use ($ids): void {
            $this->em()->remove($this->find(Category::class, $ids[0]));
            $this->em()->flush();
        });

        $this->undo($entry, ['missing_element']);

        self::assertNull($this->find(Part::class, $ids[1]));
        self::assertNotNull($this->find(Part::class, $ids[2]));
    }

    public function testStockMoveIsUndoneOnce(): void
    {
        $ids = [];
        $this->asRequest(function () use (&$ids): void {
            $part = $this->newPart('Part')->addPartLot((new PartLot())->setAmount(10))->addPartLot((new PartLot())->setAmount(1));
            $this->em()->flush();
            $ids = $part->getPartLots()->map(static fn(PartLot $lot): int => $lot->getID())->toArray();
        });
        $entry = $this->asRequest(function () use ($ids): void {
            self::getContainer()->get(PartLotWithdrawAddHelper::class)
                ->move($this->find(PartLot::class, $ids[0]), $this->find(PartLot::class, $ids[1]), 10, delete_lot_if_empty: true);
            $this->em()->flush();
        });
        self::assertNull($this->find(PartLot::class, $ids[0]));
        $this->asRequest(function () use ($ids): void {
            $this->find(PartLot::class, $ids[1])->setAmount(15);
            $this->em()->flush();
        });

        $this->undo($entry);

        self::assertSame([10.0, 5.0], array_map(fn(int $id): float => $this->find(PartLot::class, $id)->getAmount(), $ids));
    }

    public function testPreviewIsShownAgainIfOutdated(): void
    {
        $id = $this->createPart('Old');
        $entry = $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setName('Bulk')->setComment('Bulk');
            $this->em()->flush();
        });
        $crawler = $this->preview($entry);
        $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setName('Newer');
            $this->em()->flush();
        });

        $this->confirm($crawler);

        self::assertSame(['warning' => ['log.undo.request.preview_outdated']], $this->flashes());
        self::assertStringContainsString('/log/undo_request?entry='.$entry, (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['Newer', 'Bulk'], [$this->find(Part::class, $id)->getName(), $this->find(Part::class, $id)->getComment()]);
    }

    public function testUndoThatCreatesDuplicatesIsBlocked(): void
    {
        $part = $this->createPart('Old');
        $user_id = 0;
        $this->asRequest(function () use (&$user_id): void {
            $user = (new User())->setName('undo-request')->setPassword('x');
            $this->em()->persist($user);
            $this->em()->flush();
            $user_id = $user->getID();
        });
        $entry = $this->asRequest(function () use ($part, $user_id): void {
            $this->find(Part::class, $part)->setName('Bulk');
            $this->find(User::class, $user_id)->setName('undo-request2');
            $this->em()->flush();
        });
        //The name of a user must be unique
        $this->asRequest(function (): void {
            $this->em()->persist((new User())->setName('undo-request')->setPassword('x'));
            $this->em()->flush();
        });

        $crawler = $this->preview($entry);
        self::assertCount(1, $crawler->filter('.alert-danger li'));
        $form = $crawler->filter('form[action$="/log/undo_request"]');
        self::assertCount(0, $form->filter('button'));

        //It must not be possible to undo it anyway
        $this->client->request('POST', '/en/log/undo_request', ['entry' => $entry, 'redirect_back' => '/en/',
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'hash' => $form->filter('input[name="hash"]')->attr('value')]);
        $this->em()->clear();

        self::assertSame(['warning' => ['log.undo.invalid_state']], $this->flashes());
        self::assertSame('Bulk', $this->find(Part::class, $part)->getName());
    }

    public function testNothingIsSavedOnDatabaseErrors(): void
    {
        $part = $this->createPart('Old');
        $ids = [];
        $this->asRequest(function () use (&$ids): void {
            $users = [(new User())->setName('undo-a')->setPassword('x'), (new User())->setName('undo-b')->setPassword('x')];
            array_map($this->em()->persist(...), $users);
            $this->em()->flush();
            $ids = [$users[0]->getID(), $users[1]->getID()];
        });
        //The result would be valid, but the database does not allow to swap unique values in a single step
        $entry = $this->asRequest(function () use ($part, $ids): void {
            $this->find(Part::class, $part)->setName('Bulk');
            foreach ([[0, 'undo-tmp'], [1, 'undo-a'], [0, 'undo-b']] as [$user, $name]) {
                $this->find(User::class, $ids[$user])->setName($name);
                $this->em()->flush();
            }
        });

        $this->confirm($this->preview($entry));

        self::assertSame(['error' => ['log.undo.missing_data']], $this->flashes());
        self::assertSame('Bulk', $this->find(Part::class, $part)->getName());
        self::assertSame('undo-b', $this->find(User::class, $ids[0])->getName());
    }

    /**
     * @return array{int, int[]} The IDs of the part and of its lots
     */
    private function createLots(float ...$amounts): array
    {
        $part_id = 0;
        $ids = [];
        $this->asRequest(function () use ($amounts, &$part_id, &$ids): void {
            $part = $this->newPart('Part');
            foreach ($amounts as $amount) {
                $part->addPartLot((new PartLot())->setAmount($amount));
            }
            $this->em()->flush();
            $part_id = $part->getID();
            $ids = $part->getPartLots()->map(static fn(PartLot $lot): int => $lot->getID())->toArray();
        });

        return [$part_id, $ids];
    }

    private function moveStock(int $origin, int $target, float $amount): int
    {
        return $this->asRequest(function () use ($origin, $target, $amount): void {
            self::getContainer()->get(PartLotWithdrawAddHelper::class)
                ->move($this->find(PartLot::class, $origin), $this->find(PartLot::class, $target), $amount);
            $this->em()->flush();
        });
    }

    /**
     * @param  int[]  $ids
     * @return array<float|null>
     */
    private function amounts(array $ids): array
    {
        $this->em()->clear();

        return array_map(fn(int $id): ?float => $this->find(PartLot::class, $id)?->getAmount(), $ids);
    }

    private function assertNothingToUndo(int $entry, string $reason): void
    {
        $crawler = $this->preview($entry);
        self::assertResponseIsSuccessful();
        $this->assertSkipped([$reason], $crawler);
        self::assertCount(0, $crawler->filter('form[action$="/log/undo_request"] button'));
    }

    public function testStockMoveCanNotBeUndoneTwice(): void
    {
        [, $ids] = $this->createLots(10, 20);
        $entry = $this->moveStock($ids[0], $ids[1], 5);
        $last = $this->lastLogId();
        $this->undo($entry);
        self::assertSame([10.0, 20.0], $this->amounts($ids));

        $this->assertNothingToUndo($entry, 'stock_already_undone');

        //Undoing the undo does the original move again, which can then be undone again
        $this->undo($this->asLoggedRequest($last));
        self::assertSame([5.0, 25.0], $this->amounts($ids));
        $this->undo($entry);
        self::assertSame([10.0, 20.0], $this->amounts($ids));
    }

    public function testStockMoveCanNotBeUndoneViaBothLots(): void
    {
        [, $ids] = $this->createLots(10, 20);
        $this->moveStock($ids[0], $ids[1], 5);
        $logs = [];
        foreach ($ids as $id) {
            $logs[] = $this->em()->getRepository(ElementEditedLogEntry::class)
                ->findOneBy(['target_id' => $id, 'target_type' => LogTargetType::PART_LOT], ['id' => 'DESC'])->getID();
        }
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $this->client->request('GET', '/en/log/undo', ['undo' => $logs[0]]);
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());
        self::assertSame([10.0, 20.0], $this->amounts($ids));

        $this->client->request('GET', '/en/log/undo', ['undo' => $logs[1]]);

        self::assertResponseRedirects();
        self::assertContains('log.undo.stock_move_already_undone', $this->flashes()['warning'] ?? []);
    }

    public function testStockMoveToNewLotInWebInterface(): void
    {
        [$part, $ids] = $this->createLots(10);
        $location = 0;
        $this->asRequest(function () use (&$location): void {
            $element = (new StorageLocation())->setName('Location');
            $this->em()->persist($element);
            $this->em()->flush();
            $location = $element->getID();
        });
        $last = $this->lastLogId();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $token = $this->client->request('GET', "/en/part/$part/info")->filter('input[name="_csfr"]')->attr('value');
        $this->client->request('POST', "/en/part/$part/add_withdraw", ['_csfr' => $token, 'lot_id' => $ids[0], 'target_id' => 'new',
            'action' => 'move', 'amount' => 4, 'comment' => 'My comment', 'part_lot' => ['storage_location' => $location]]);
        self::assertSame(['success' => ['part.withdraw.success']], $this->flashes());
        $this->em()->clear();
        $lots = $this->find(Part::class, $part)->getPartLots()->map(static fn(PartLot $lot): float => $lot->getAmount())->toArray();
        self::assertSame([6.0, 4.0], $lots);
        $created = $this->em()->getRepository(ElementCreatedLogEntry::class)->findOneBy(['target_type' => LogTargetType::PART_LOT], ['id' => 'DESC']);
        self::assertSame('My comment', $created->getComment());
        $entry = $this->asLoggedRequest($last);

        $this->undo($entry);

        self::assertSame([10.0, null], $this->amounts([$ids[0], $created->getTargetID()]));
    }

    /**
     * Marks the entries of a real request as created by the web interface, as the tests are run on the console.
     */
    private function asLoggedRequest(int $last_id): int
    {
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.access_method = :method WHERE l.id > :id')
            ->setParameter('method', AccessMethod::WEB)->setParameter('id', $last_id)->execute();
        $this->em()->clear();

        return (int) $this->em()->createQuery('SELECT MIN(l.id) FROM '.AbstractLogEntry::class.' l WHERE l.id > :id AND l.target_type = :type')
            ->setParameter('id', $last_id)->setParameter('type', LogTargetType::PART_LOT)->getSingleScalarResult();
    }

    /**
     * Older entries do not contain the ID of a target lot, that was created together with the move.
     */
    public function testStockIsNotLostIfTheTargetIsUnknown(): void
    {
        [$part, $ids] = $this->createLots(10);
        $entry = $this->asRequest(function () use ($ids): void {
            $origin = $this->find(PartLot::class, $ids[0]);
            $target = new PartLot();
            $origin->getPart()->addPartLot($target);
            self::getContainer()->get(PartLotWithdrawAddHelper::class)->move($origin, $target, 4);
            $this->em()->flush();
        });

        $this->assertSkipped(['stock', 'stock_kept'], $this->preview($entry));
        $lots = $this->find(Part::class, $part)->getPartLots()->map(static fn(PartLot $lot): float => $lot->getAmount())->toArray();
        self::assertSame([6.0, 4.0], $lots);
    }

    public function testStockMoveNeedsPermission(): void
    {
        [, $ids] = $this->createLots(10, 20);
        $this->moveStock($ids[0], $ids[1], 5);
        //E.g. the edits were removed by partdb:logs:purge
        $this->em()->createQuery('DELETE FROM '.ElementEditedLogEntry::class.' l')->execute();
        $entry = $this->em()->getRepository(PartStockChangedLogEntry::class)->findOneBy([], ['id' => 'DESC'])->getID();
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('system', 'show_logs', true)
            ->setPermissionValue('parts', 'show_history', true)->setPermissionValue('parts', 'revert_element', false);
        $this->em()->flush();

        $this->assertRefused($entry, 'log.undo.request.no_permission', 'user');
    }

    public function testReservedStockIsKept(): void
    {
        [, $ids] = $this->createLots(0);
        $entry = $this->asRequest(function () use ($ids): void {
            $this->find(PartLot::class, $ids[0])->setAmount(10);
            $this->em()->flush();
        });
        $this->asRequest(function () use ($ids): void {
            $lot = $this->find(PartLot::class, $ids[0]);
            $project = (new Project())->setName('Project');
            $bom_entry = (new ProjectBOMEntry())->setPart($lot->getPart())->setQuantity(8);
            $project->addBomEntry($bom_entry);
            $plan = (new PlannedBuild())->setProject($project);
            $plan->addReservation(new PartLotReservation($plan, $bom_entry, $lot, 8));
            $this->em()->persist($project);
            $this->em()->persist($plan);
            $this->em()->flush();
        });

        $this->assertNothingToUndo($entry, 'stock_reserved');
    }

    public function testParametersNeedPermissionOfTheirOwner(): void
    {
        $id = 0;
        $create = $this->asRequest(function () use (&$id): void {
            $category = (new Category())->setName('Category');
            $parameter = (new CategoryParameter())->setName('Old');
            $category->addParameter($parameter);
            $this->em()->persist($category);
            $this->em()->flush();
            $id = $parameter->getID();
        });
        self::assertGreaterThan(0, $create);
        $edit = $this->asRequest(function () use ($id): void {
            $this->find(CategoryParameter::class, $id)->setName('New');
            $this->em()->flush();
        });
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('system', 'show_logs', true)
            ->setPermissionValue('parts', 'revert_element', true)
            ->setPermissionValue('categories', 'revert_element', false);
        $this->em()->flush();

        $this->assertRefused($edit, 'log.undo.request.no_permission', 'user');
        $this->client->request('GET', '/en/log/undo', ['undo' => $edit]);
        self::assertResponseStatusCodeSame(403);

        //Remove the old flash messages
        $this->client->getCookieJar()->clear();
        $delete = $this->asRequest(function () use ($id): void {
            $parameter = $this->find(CategoryParameter::class, $id);
            $parameter->getElement()->removeParameter($parameter);
            $this->em()->flush();
        });
        $this->assertRefused($delete, 'log.undo.request.no_permission', 'user');
        $this->client->getCookieJar()->clear();
        $this->undo($delete);
        self::assertSame('New', $this->find(CategoryParameter::class, $id)->getName());
    }

    public function testMissingAssociationsAreSkipped(): void
    {
        [$other, $id] = [$this->createPart('Other'), 0];
        $elements = [];
        $this->asRequest(function () use (&$id, &$elements): void {
            $category = (new Category())->setName('Old category');
            $footprint = (new Footprint())->setName('Old footprint');
            $this->em()->persist($category);
            $this->em()->persist($footprint);
            $part = $this->newPart('Part', $category)->setFootprint($footprint);
            $this->em()->flush();
            $id = $part->getID();
            $elements = [[Category::class, $category->getID()], [Footprint::class, $footprint->getID()]];
        });
        $entry = $this->asRequest(function () use ($id, $other): void {
            $this->find(Part::class, $id)->setName('Bulk')->setCategory($this->find(Category::class, 1))->setFootprint($this->find(Footprint::class, 1));
            $this->find(Part::class, $other)->setName('Bulk');
            $this->em()->flush();
        });
        $this->asRequest(function () use ($elements): void {
            foreach ($elements as [$class, $element]) {
                $this->em()->remove($this->find($class, $element));
            }
            $this->em()->flush();
        });

        $this->undo($entry, ['missing_element']);

        $part = $this->find(Part::class, $id);
        self::assertSame(['Part', 1, 1], [$part->getName(), $part->getCategory()->getID(), $part->getFootprint()?->getID()]);
        self::assertSame('Other', $this->find(Part::class, $other)->getName());
    }

    /**
     * @return array{int, int, int} The IDs of the two parts, and the log entry that removed the tags of the first one
     */
    private function removeTags(): array
    {
        [$a, $b] = [$this->createPart('A'), $this->createPart('B')];
        $this->asRequest(function () use ($a, $b): void {
            $this->find(Part::class, $a)->setTags('common-tag,rare-tag');
            $this->find(Part::class, $b)->setTags('common-tag');
            $this->em()->flush();
        });
        $entry = $this->asRequest(function () use ($a): void {
            $this->find(Part::class, $a)->setTags('');
            $this->em()->flush();
        });

        return [$a, $b, $entry];
    }

    public function testDeletedAndExistingTagsAreRestoredTogether(): void
    {
        [$a, , $entry] = $this->removeTags();

        $this->undo($entry);

        self::assertEqualsCanonicalizing(['common-tag', 'rare-tag'], explode(',', $this->find(Part::class, $a)->getTags()));
    }

    /**
     * Tags are deleted automatically if no part uses them anymore, so a part can lose them in different requests.
     */
    public function testTagsDeletedLaterAreCreatedAgain(): void
    {
        $ids = [$this->createPart('A'), $this->createPart('B'), $this->createPart('C')];
        $set_tags = fn (string ...$tags): int => $this->asRequest(function () use ($ids, $tags): void {
            foreach ($tags as $i => $names) {
                $this->find(Part::class, $ids[$i])->setTags($names);
            }
            $this->em()->flush();
        });
        $tag_id = fn (string $name): ?int => $this->em()->getRepository(Tag::class)->findOneByName($name)?->getID();

        //One part is deleted by the request, two others are edited
        $set_tags('common-tag,rare-tag', 'common-tag,other-tag', 'common-tag');
        $rare_id = $tag_id('rare-tag');
        $part = 0;
        $this->asRequest(function () use (&$part): void {
            $element = $this->newPart('Deleted')->setTags('common-tag');
            $this->em()->flush();
            $part = $element->getID();
        });
        $entry = $this->asRequest(function () use ($ids, $part): void {
            $this->find(Part::class, $ids[0])->setTags('');
            $this->find(Part::class, $ids[1])->setTags('other-tag');
            $this->em()->remove($this->find(Part::class, $part));
            $this->em()->flush();
        });
        self::assertNull($tag_id('rare-tag'));
        $set_tags('', 'other-tag', '');
        self::assertNull($tag_id('common-tag'));

        $crawler = $this->preview($entry);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('common-tag', $crawler->filter('table')->text());
        //The preview must not save anything
        self::assertNull($tag_id('common-tag'));
        $this->undo($entry);

        $names = fn (int $id): array => $this->find(Part::class, $id)->getTagNames();
        self::assertSame([['common-tag', 'rare-tag'], ['common-tag', 'other-tag'], [], ['common-tag']],
            array_map($names, [...$ids, $part]));
        self::assertSame($rare_id, $tag_id('rare-tag'));
        self::assertGreaterThan(0, $tag_id('common-tag'));
        self::assertSame(1, $this->em()->getRepository(Tag::class)->count(['name' => 'common-tag']));

        //New tags get normal IDs again afterward
        $set_tags('common-tag,new-tag');
        self::assertGreaterThan(0, $tag_id('new-tag'));
    }

    public function testRecreatedTagIsUsed(): void
    {
        [$a, $b, $entry] = $this->removeTags();
        $this->asRequest(function () use ($b): void {
            $this->find(Part::class, $b)->setTags('common-tag,rare-tag');
            $this->em()->flush();
        });

        $this->undo($entry, ['name_in_use']);

        self::assertEqualsCanonicalizing(['common-tag', 'rare-tag'], explode(',', $this->find(Part::class, $a)->getTags()));
    }

    public function testDeletedPartWithUsedIPNIsSkipped(): void
    {
        [$other, $id] = [$this->createPart('Other'), 0];
        $this->asRequest(function () use (&$id): void {
            $part = $this->newPart('Part')->setIpn('undo-ipn');
            $this->em()->flush();
            $id = $part->getID();
        });
        $entry = $this->asRequest(function () use ($id, $other): void {
            $this->em()->remove($this->find(Part::class, $id));
            $this->find(Part::class, $other)->setName('Bulk');
            $this->em()->flush();
        });
        $this->asRequest(function (): void {
            $this->newPart('New')->setIpn('undo-ipn');
            $this->em()->flush();
        });

        $this->undo($entry, ['name_in_use']);

        self::assertNull($this->find(Part::class, $id));
        self::assertSame('Other', $this->find(Part::class, $other)->getName());
    }

    public function testUsersAreKept(): void
    {
        $ids = [];
        $entry = $this->asRequest(function () use (&$ids): void {
            foreach (['undo-self', 'undo-changed', 'undo-unused'] as $name) {
                $user = (new User())->setName($name)->setPassword('x')->setNeedPwChange(false);
                $user->getPermissions()->setPermissionValue('system', 'show_logs', true);
                foreach (['read', 'show_history', 'revert_element', 'edit_permissions', 'delete'] as $operation) {
                    $user->getPermissions()->setPermissionValue('users', $operation, true);
                }
                $this->em()->persist($user);
                $this->em()->flush();
                $ids[] = $user->getID();
            }
        });
        //Only a field that is never logged is changed
        $this->asRequest(function () use ($ids): void {
            $this->find(User::class, $ids[1])->setPassword('y');
            $this->em()->flush();
        });

        $crawler = $this->preview($entry, 'undo-self');
        self::assertResponseIsSuccessful();
        $this->assertSkipped(['protected_user', 'element_changed_later'], $crawler);
        $this->confirm($crawler);

        self::assertSame([true, true, false], array_map(fn(int $id): bool => $this->find(User::class, $id) !== null, $ids));
    }

    /**
     * The settings can be changed, so that the log does not contain what was changed.
     */
    public function testUnknownNewerChangesAreKept(): void
    {
        $id = $this->createPart('Old');
        $entry = $this->asRequest(function () use ($id): void {
            $this->find(Part::class, $id)->setName('Bulk');
            $this->em()->flush();
        });
        $this->asRequest(function () use ($id): void {
            $this->em()->persist(new ElementEditedLogEntry($this->find(Part::class, $id)));
            $this->em()->flush();
        });

        $this->assertNothingToUndo($entry, 'changed_later');
    }

    public function testEverythingIsRefusedWithoutPermission(): void
    {
        $part = $this->createPart('Old');
        $entry = $this->asRequest(function () use ($part): void {
            $this->find(Part::class, $part)->setName('Bulk');
            $this->em()->persist((new Category())->setName('New'));
            $this->em()->flush();
        });
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('system', 'show_logs', true)
            ->setPermissionValue('parts', 'revert_element', true)
            ->setPermissionValue('categories', 'revert_element', false);
        $this->em()->flush();

        $this->assertRefused($entry, 'log.undo.request.no_permission', 'user');
    }

    public function testConsoleCommandsAreRefused(): void
    {
        $entry = $this->asRequest(function (): void {
            $this->newPart('Part');
            $this->em()->flush();
        }, AccessMethod::CLI);

        $this->assertRefused($entry, 'log.undo.request.not_supported');
        $this->client->request('GET', "/en/log/$entry/details");
        self::assertSelectorNotExists('a[href*="undo_request"]');
    }

    public function testPlannedBuildsAreRefused(): void
    {
        $entry = $this->asRequest(function (): void {
            $project = (new Project())->setName('Project');
            $this->em()->persist($project);
            $this->em()->persist((new PlannedBuild())->setProject($project));
            $this->em()->flush();
        });

        $this->assertRefused($entry, 'log.undo.request.contains_build');
    }

    public function testTooManyChangesAreRefused(): void
    {
        $part = $this->createPart();
        $entry = $this->asRequest(function () use ($part): void {
            for ($i = 0; $i <= RequestUndoHandler::MAX_CHANGES; $i++) {
                $this->em()->persist(new ElementEditedLogEntry($this->find(Part::class, $part)));
            }
            $this->em()->flush();
        });

        $this->assertRefused($entry, 'log.undo.request.too_many_changes');
    }

    public function testButtonIsShownInLogDetails(): void
    {
        $part = $this->createPart();
        $entry = $this->em()->getRepository(ElementCreatedLogEntry::class)->findOneBy(['target_id' => $part], ['id' => 'DESC']);
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $this->client->request('GET', '/en/log/'.$entry->getID().'/details');

        self::assertSelectorExists('a[href*="undo_request?entry='.$entry->getID().'"]');
    }
}
