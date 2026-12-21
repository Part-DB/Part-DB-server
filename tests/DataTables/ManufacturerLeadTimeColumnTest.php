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
use App\Entity\Parts\Part;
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
    private function requestSorted(KernelBrowser $client, string $direction): array
    {
        $table = self::getContainer()->get(DataTableFactory::class)->createFromType(PartsDataTable::class);
        $column = $table->getColumnByName('manufacturerLeadTime')->getIndex();

        $client->request('POST', '/en/parts', ['_dt' => 'dt', 'order' => [['column' => $column, 'dir' => $direction]]]);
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
}
