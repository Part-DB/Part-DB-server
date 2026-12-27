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

use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

#[Group("slow")]
#[Group("DB")]
final class LogUndoPreviewTest extends WebTestCase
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

    private function createPart(): Part
    {
        $part = (new Part())->setName('Name 0')->setTags('old');
        $part->setCategory($this->em()->find(Category::class, 1));
        $part->addPartLot((new PartLot())->setDescription('<b>Lot</b>'));
        $this->em()->persist($part);
        $this->em()->flush();

        return $part;
    }

    private function logId(string $type, int $partId): int
    {
        return $this->em()->getRepository($type)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => $partId], ['id' => 'DESC'])->getID();
    }

    private function preview(string $mode, int $logId, string $user = 'admin', string $redirect = '/en/'): Crawler
    {
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => $user]));
        $crawler = $this->client->request('GET', '/en/log/undo', [$mode => $logId, 'redirect_back' => $redirect]);
        $this->em()->clear();

        return $crawler;
    }

    public function testChangesAreShownButNotSaved(): void
    {
        $part = $this->createPart();
        $part->setName('Name 1')->setTags('new');
        $this->em()->flush();
        $logs = $this->em()->getRepository(ElementEditedLogEntry::class)->count([]);

        $crawler = $this->preview('undo', $this->logId(ElementEditedLogEntry::class, $part->getID()));

        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('table tbody tr')->each(static fn(Crawler $row): string => $row->text());
        self::assertCount(2, $rows);
        self::assertStringContainsString('"Name 1" "Name 0"', $rows[0]);
        self::assertStringContainsString('"new" "old"', $rows[1]);
        self::assertSelectorNotExists('.alert-warning');
        self::assertSame('Name 1', $this->em()->find(Part::class, $part->getID())->getName());
        self::assertSame($logs, $this->em()->getRepository(ElementEditedLogEntry::class)->count([]));
    }

    /**
     * Long texts are shortened in the preview, but a change at their end must still be shown.
     */
    public function testChangeAtEndOfLongTextIsShown(): void
    {
        $part = $this->createPart();
        $text = str_repeat('ä', 1500);
        $part->setComment($text.' Last paragraph');
        $this->em()->flush();
        $part->setComment($text);
        $this->em()->flush();

        $crawler = $this->preview('undo', $this->logId(ElementEditedLogEntry::class, $part->getID()));

        self::assertStringContainsString('Last paragraph', $crawler->filter('table tbody tr')->text());
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());
        $this->em()->clear();
        self::assertSame($text.' Last paragraph', $this->em()->find(Part::class, $part->getID())->getComment());
    }

    public function testChangedOrderOfAlternativeNamesIsShown(): void
    {
        $category = (new Category())->setName('Category')->setAlternativeNames(['A', 'B']);
        $this->em()->persist($category);
        $this->em()->flush();
        $category->setAlternativeNames(['B', 'A']);
        $this->em()->flush();
        $log = $this->em()->getRepository(ElementEditedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::CATEGORY, 'target_id' => $category->getID()], ['id' => 'DESC']);

        $crawler = $this->preview('undo', $log->getID());

        self::assertStringContainsString('"B, A" "A, B"', $crawler->filter('table tbody tr')->text());
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());
        $this->em()->clear();
        self::assertSame(['A', 'B'], $this->em()->find(Category::class, $category->getID())->getAlternativeNames());
    }

    public function testNewerChangesAreMarkedAsConflict(): void
    {
        $part = $this->createPart();
        $part->setName('Name 1')->setComment('Comment');
        $this->em()->flush();
        $logId = $this->logId(ElementEditedLogEntry::class, $part->getID());
        $part->setName('Name 2');
        $this->em()->flush();

        $crawler = $this->preview('undo', $logId);

        self::assertCount(1, $crawler->filter('.alert-warning'));
        //Only the name was changed again
        self::assertCount(2, $crawler->filter('table tbody tr'));
        self::assertCount(1, $crawler->filter('tr.table-warning'));
        self::assertStringContainsString('"Name 2" "Name 0"', $crawler->filter('tr.table-warning')->text());
    }

    public function testNothingToChange(): void
    {
        $part = $this->createPart();
        $part->setName('Name 1');
        $this->em()->flush();
        $logId = $this->logId(ElementEditedLogEntry::class, $part->getID());
        $part->setName('Name 0');
        $this->em()->flush();

        $this->preview('undo', $logId);

        self::assertSelectorExists('.alert-info');
        self::assertSelectorNotExists('button[name="undo"]');
    }

    public function testUndeletedElementsAreListed(): void
    {
        $part = $this->createPart();
        $partId = $part->getID();
        $this->em()->remove($part);
        $this->em()->flush();

        $crawler = $this->preview('undo', $this->logId(ElementDeletedLogEntry::class, $partId));

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.card-body ul li'));
        self::assertCount(1, $crawler->filter('button[name="undo"]'));
        self::assertNull($this->em()->find(Part::class, $partId));
    }

    public function testUndoCreationShowsDeletion(): void
    {
        $part = $this->createPart();

        $crawler = $this->preview('undo', $this->logId(ElementCreatedLogEntry::class, $part->getID()));

        self::assertStringContainsString('Name 0', $crawler->filter('.card-body ul li')->text());
        self::assertNotNull($this->em()->find(Part::class, $part->getID()));
    }

    public function testPermissionIsNeeded(): void
    {
        $part = $this->createPart();
        $part->setName('Name 1');
        $this->em()->flush();

        $this->preview('undo', $this->logId(ElementEditedLogEntry::class, $part->getID()), 'noread');

        self::assertResponseStatusCodeSame(403);
    }

    public function testExternalRedirectTargetsAreNotUsed(): void
    {
        $part = $this->createPart();
        $part->setName('Name 1');
        $this->em()->flush();

        $crawler = $this->preview('undo', $this->logId(ElementEditedLogEntry::class, $part->getID()), redirect: 'javascript:alert(1)');

        self::assertCount(0, $crawler->filter('a[href^="javascript:"]'));
        self::assertSame('/en/log/', $crawler->filter('input[name="redirect_back"]')->attr('value'));
    }

    public function testUnknownLogEntry(): void
    {
        $this->preview('undo', 99999999);
        self::assertResponseStatusCodeSame(404);
        $this->preview('invalid', 1);
        self::assertResponseStatusCodeSame(400);
    }
}
