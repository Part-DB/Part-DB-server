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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PartsDataTableSortableColumnsTest extends KernelTestCase
{
    /**
     * @return array<string, string>
     */
    private function getSortableColumns(): array
    {
        $table = self::getContainer()->get(DataTableFactory::class)->createFromType(PartsDataTable::class);

        return PartsDataTable::getSortableColumns($table);
    }

    public function testColumnsWithAnOrderFieldAreSortable(): void
    {
        $columns = $this->getSortableColumns();

        foreach (['name', 'category', 'footprint', 'storelocation', 'amount', 'ipn'] as $name) {
            self::assertArrayHasKey($name, $columns);
        }
    }

    /**
     * These columns have no order field of their own (the adapter derives it from the name of the column later), but
     * the columns are sortable unless they are marked otherwise.
     */
    public function testColumnsWithoutAnOrderFieldAreSortable(): void
    {
        $columns = $this->getSortableColumns();

        foreach (['id', 'description', 'minamount', 'addedDate', 'lastModified', 'needs_review', 'favorite', 'manufacturing_status', 'mass'] as $name) {
            self::assertArrayHasKey($name, $columns);
            self::assertNotSame('', $columns[$name]);
        }
    }

    /**
     * A column is sortable unless it opts out, so a new column without anything to sort by would fail when it is sorted.
     * Such a column has to set "orderable" to false, or an order field.
     */
    public function testEverySortableColumnHasSomethingToSortBy(): void
    {
        $table = self::getContainer()->get(DataTableFactory::class)->createFromType(PartsDataTable::class);
        $metadata = self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata(Part::class);

        foreach ($table->getColumns() as $column) {
            if (!$column->isOrderable()) {
                continue;
            }

            self::assertTrue(
                !empty($column->getOrderField()) || isset($metadata->fieldMappings[$column->getName()]),
                sprintf('The column "%s" is sortable, but has no order field and is no field of the part', $column->getName())
            );
        }
    }

    public function testColumnsWithoutAValueCanNotBeSortedBy(): void
    {
        $columns = $this->getSortableColumns();

        foreach (['select', 'picture', 'row_color', 'reserved_amount', 'available_amount', 'supplier_available_amount', 'attachments', 'eda_status', 'edit'] as $name) {
            self::assertArrayNotHasKey($name, $columns);
        }
    }
}
