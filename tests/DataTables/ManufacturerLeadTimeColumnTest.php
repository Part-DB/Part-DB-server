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

namespace App\Tests\DataTables;

use App\DataTables\PartsDataTable;
use App\DataTables\ProjectBomEntriesDataTable;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ManufacturerLeadTimeColumnTest extends WebTestCase
{
    private function prepare(): KernelBrowser
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $client->catchExceptions(false);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        //Part 1: entered lead time of 30 weeks
        $em->find(Part::class, 1)->setManufacturerLeadTimeWeeks(30)->setManufacturerLeadTimeNote('Quotation');
        //Part 3: 10 weeks of its supplier, the 100 weeks of its obsolete orderdetail do not count
        foreach ($em->find(Part::class, 3)->getOrderdetails() as $orderdetail) {
            $orderdetail->setAvailability(null, $orderdetail->isObsolete() ? 700 : 70);
        }
        //Part 2 has no lead time at all
        $em->flush();

        return $client;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requestSorted(KernelBrowser $client, string $direction, array $filter = []): array
    {
        $table = self::getContainer()->get(DataTableFactory::class)->createFromType(PartsDataTable::class);
        $column = $table->getColumnByName('manufacturerLeadTime')->getIndex();

        $client->request('POST', '/en/parts'.($filter !== [] ? '?'.http_build_query(['part_filter' => $filter]) : ''), ['_dt' => 'dt', 'order' => [['column' => $column, 'dir' => $direction]]]);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true)['data'];
    }

    public function testColumnShowsEnteredOrSuppliersLeadTime(): void
    {
        $rows = $this->requestSorted($this->prepare(), 'desc');

        $this->assertStringContainsString('30 wk.', (string) $rows[0]['manufacturerLeadTime']);
        $this->assertStringContainsString('entered: Quotation', (string) $rows[0]['manufacturerLeadTime']);
        $this->assertStringContainsString('10 wk.', (string) $rows[1]['manufacturerLeadTime']);
        $this->assertStringContainsString('text-muted', (string) $rows[1]['manufacturerLeadTime']);
        $this->assertStringContainsString('median lead time of the suppliers', (string) $rows[1]['manufacturerLeadTime']);
        $this->assertSame('', (string) $rows[2]['manufacturerLeadTime']);
    }

    public function testPartsWithoutLeadTimeAreSortedLast(): void
    {
        $client = $this->prepare();

        $ascending = array_map(static fn (array $row): string => strip_tags((string) $row['manufacturerLeadTime']),
            $this->requestSorted($client, 'asc'));
        $this->assertSame(['10 wk.', '30 wk.', ''], array_map('trim', $ascending));

        $descending = array_map(static fn (array $row): string => strip_tags((string) $row['manufacturerLeadTime']),
            $this->requestSorted($client, 'desc'));
        $this->assertSame(['30 wk.', '10 wk.', ''], array_map('trim', $descending));
    }

    public function testSortingDoesNotChangeTheFilteredParts(): void
    {
        $client = $this->prepare();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        //Part 3 has several orderdetails, which must not multiply the counted lots
        $part = $em->find(Part::class, 3);
        $this->assertGreaterThan(1, $part->getOrderdetails()->count());
        while ($part->getPartLots()->count() < 4) {
            $part->addPartLot(new PartLot());
        }
        $em->flush();

        $rows = $this->requestSorted($client, 'asc', ['lotCount' => ['operator' => '=', 'value1' => 4]]);

        $this->assertSame([3], array_map(static fn (array $row): int => (int) $row['id'], $rows));
    }

    public function testBomEntriesCanBeSortedByLeadTime(): void
    {
        $client = $this->prepare();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = (new Project())->setName('Lead time sorting');
        $em->persist($project);
        $entries = [
            ['Without part', null],
            ['Part 2', $em->find(Part::class, 2)],
            ['Part 3', $em->find(Part::class, 3)],
            ['Part 1', $em->find(Part::class, 1)],
        ];
        foreach ($entries as [$name, $part]) {
            $entry = (new ProjectBOMEntry())->setName($name)->setQuantity(1);
            if ($part !== null) {
                $entry->setPart($part);
            }
            $project->addBomEntry($entry);
        }
        $em->flush();

        $table = self::getContainer()->get(DataTableFactory::class)
            ->createFromType(ProjectBomEntriesDataTable::class, ['project' => $project]);
        $column = $table->getColumnByName('manufacturerLeadTime')->getIndex();

        foreach (['asc' => ['10 wk.', '30 wk.'], 'desc' => ['30 wk.', '10 wk.']] as $direction => $expected) {
            $client->request('POST', sprintf('/en/project/%d/info', $project->getID()),
                ['_dt' => 'dt', 'order' => [['column' => $column, 'dir' => $direction]]]);
            $this->assertResponseIsSuccessful();

            $rows = json_decode((string) $client->getResponse()->getContent(), true)['data'];
            $leadTimes = array_map(static fn (array $row): string => trim(strip_tags((string) $row['manufacturerLeadTime'])),
                $rows);
            //Entries without a lead time (part 2 and the entry without part) are sorted last
            $this->assertSame([...$expected, '', ''], $leadTimes, $direction);
        }
    }
}
