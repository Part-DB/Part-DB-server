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

namespace App\Tests\DataTables\Filters;

use App\DataTables\Filters\PartFilter;
use App\Entity\Parts\Category;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Services\Trees\NodesListBuilder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PartFilterAmountSumTest extends KernelTestCase
{
    public static function filterProvider(): iterable
    {
        yield ['=', 0.3, null, ['noise_above']];
        yield ['=', 0.8, null, ['noise_below']];
        yield ['!=', 0.3, null, ['noise_below']];
        yield ['>', 0.3, null, ['noise_below']];
        yield ['<=', 0.3, null, ['noise_above']];
        yield ['<', 0.8, null, ['noise_above']];
        yield ['>=', 0.8, null, ['noise_below']];
        yield ['BETWEEN', 0.1, 0.3, ['noise_above']];
        yield ['BETWEEN', 0.8, 1, ['noise_below']];
    }

    /**
     * The sums of the stock differ slightly from the expected value because of floating point noise. This must not matter.
     */
    #[DataProvider('filterProvider')]
    public function testFloatingPointNoiseIsIgnored(string $operator, float|int $value1, float|int|null $value2, array $expected): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $unit = new MeasurementUnit();
        $unit->setName('Test unit');
        $unit->setIsInteger(false);
        $em->persist($unit);

        //0.1 + 0.2 is slightly more than 0.3, 0.7 + 0.1 is slightly less than 0.8
        foreach (['noise_above' => [0.1, 0.2], 'noise_below' => [0.7, 0.1]] as $name => $amounts) {
            $part = (new Part())->setName($name)->setCategory($em->find(Category::class, 1))->setPartUnit($unit);
            foreach ($amounts as $amount) {
                $part->addPartLot((new PartLot())->setAmount($amount));
            }
            $em->persist($part);
        }
        $em->flush();

        $filter = new PartFilter(self::getContainer()->get(NodesListBuilder::class), $em);
        $filter->amountSum->setOperator($operator);
        $filter->amountSum->setValue1($value1);
        $filter->amountSum->setValue2($value2);

        $qb = $em->createQueryBuilder()
            ->select('part.name')
            ->from(Part::class, 'part')
            ->where('part.name LIKE :prefix')
            ->setParameter('prefix', 'noise_%')
            ->orderBy('part.name');
        $filter->amountSum->apply($qb);

        $this->assertSame($expected, array_column($qb->getQuery()->getArrayResult(), 'name'));
    }
}
