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

namespace App\Tests\Services\ValueHistory;

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\ValueHistory\ValueHistoryCollector;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Services\ValueHistory\ValueHistorySample;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ValueHistoryCollectorTest extends KernelTestCase
{
    private ValueHistoryCollector $collector;
    private ValueHistorySettings $settings;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->collector = self::getContainer()->get(ValueHistoryCollector::class);
        $this->settings = self::getContainer()->get(ValueHistorySettings::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->settings->enabled = false;
        $this->settings->metrics = ValueHistoryMetric::cases();
        $this->settings->parameters = "Voltage\nTracked: *";
        $this->settings->priceQuantities = '1, 100';
    }

    public static function numberProvider(): \Generator
    {
        yield ['1234', 1234.0];
        yield ['-12.5', -12.5];
        yield ['+3', 3.0];
        yield ['1,5', 1.5];
        yield ['1.234.567', 1234567.0];
        yield ['1,234,567', 1234567.0];
        yield ['1,234.5', 1234.5];
        yield ['1.234,5', 1234.5];
        yield ['1 234', 1234.0];
        yield ["1'234", 1234.0];
        yield [' 42 ', 42.0];
        yield ['', null];
        yield ['abc', null];
        yield ['12 pcs', null];
        yield ['1.2.3,4,5', null];
        yield ['2026-12-17', null];
    }

    #[DataProvider('numberProvider')]
    public function testParseNumber(string $text, ?float $expected): void
    {
        $this->assertSame($expected, ValueHistoryCollector::parseNumber($text));
    }

    public function testNumericValue(): void
    {
        $this->assertSame(5.0, ValueHistoryCollector::numericValue(1.0, 5.0, 10.0, '7'));
        $this->assertSame(5.5, ValueHistoryCollector::numericValue(1.0, null, 10.0, '7'));
        $this->assertSame(10.0, ValueHistoryCollector::numericValue(null, null, 10.0, '7'));
        $this->assertSame(1.0, ValueHistoryCollector::numericValue(1.0, null, null, '7'));
        $this->assertSame(7.0, ValueHistoryCollector::numericValue(null, null, null, '7'));
        $this->assertNull(ValueHistoryCollector::numericValue(null, null, null, 'seven'));
    }

    public function testNothingIsCollectedIfDisabled(): void
    {
        $this->assertSame([], $this->collector->getRecordedMetrics());
        $this->assertSame([], $this->collector->collect($this->createPart()));
    }

    public function testCollectsAllMetrics(): void
    {
        $this->settings->enabled = true;
        $part = $this->createPart();

        $samples = [];
        foreach ($this->collector->collect($part) as $sample) {
            $samples[$sample->metric->value.'|'.$sample->series] = $sample;
        }
        $orderdetail = $part->getOrderdetails()->first();
        $series = 'orderdetail:'.$orderdetail->getID();

        $this->assertSame([$series => 1000.0, $series.'|lead' => 84.0], [
            $series => $samples['supplier_stock|'.$series]->value,
            $series.'|lead' => $samples['supplier_lead_time|'.$series]->value,
        ]);
        $this->assertSame('Collector supplier (C-1)', $samples['supplier_stock|'.$series]->label);
        $this->assertEquals(new \DateTimeImmutable('2026-12-01 10:00', new \DateTimeZone('UTC')), $samples['supplier_stock|'.$series]->observed_at);
        $this->assertSame('d', $samples['supplier_lead_time|'.$series]->unit);

        //The price at each quantity, in the base currency
        $this->assertSame(0.5, $samples['supplier_price|'.$series.':1']->value);
        $this->assertSame(0.25, $samples['supplier_price|'.$series.':100']->value);
        $this->assertSame('Collector supplier (C-1) @ 100', $samples['supplier_price|'.$series.':100']->label);
        $this->assertSame('EUR', $samples['supplier_price|'.$series.':100']->unit);

        //The own stock, without the lot with an unknown amount
        $this->assertSame(15.0, $samples['instock|total']->value);
        $this->assertSame('m', $samples['instock|total']->unit);

        //Only the recorded parameters with a numeric value, each name once
        $this->assertSame(5.0, $samples['parameter|Voltage']->value);
        $this->assertSame('V', $samples['parameter|Voltage']->unit);
        $this->assertSame(66496.0, $samples['parameter|Tracked: Stock']->value);
        $this->assertArrayNotHasKey('parameter|Tracked: Text', $samples);
        $this->assertArrayNotHasKey('parameter|Untracked', $samples);
        $this->assertCount(7, $samples);
    }

    public function testOnlyTheRecordedMetricsAreCollected(): void
    {
        $this->settings->enabled = true;
        $this->settings->metrics = [ValueHistoryMetric::INSTOCK];

        $metrics = array_map(static fn(ValueHistorySample $sample) => $sample->metric, $this->collector->collect($this->createPart()));
        $this->assertSame([ValueHistoryMetric::INSTOCK], $metrics);
    }

    public function testAPartWithoutLotsHasNoOwnStock(): void
    {
        $this->settings->enabled = true;
        $this->settings->metrics = [ValueHistoryMetric::INSTOCK];
        $part = new Part();

        $this->assertSame([], $this->collector->collect($part));
    }

    private function createPart(): Part
    {
        $supplier = new Supplier();
        $supplier->setName('Collector supplier');
        $unit = new MeasurementUnit();
        $unit->setName('Meter');
        $unit->setUnit('m');
        $unit->setIsInteger(false);
        $this->em->persist($supplier);
        $this->em->persist($unit);

        $part = new Part();
        $part->setName('Collector test part');
        $part->setCategory($this->em->find(Category::class, 1));
        $part->setPartUnit($unit);

        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setSupplierpartnr('C-1');
        $orderdetail->setAvailability(1000.0, 84, new \DateTimeImmutable('2026-12-01 10:00', new \DateTimeZone('UTC')));
        foreach ([1 => '0.5', 100 => '0.25'] as $quantity => $price) {
            $pricedetail = new Pricedetail();
            $pricedetail->setMinDiscountQuantity($quantity);
            $pricedetail->setPrice(BigDecimal::of($price));
            $orderdetail->addPricedetail($pricedetail);
        }
        $part->addOrderdetail($orderdetail);

        foreach ([10.0 => false, 5.0 => false, 100.0 => true] as $amount => $unknown) {
            $lot = new PartLot();
            $lot->setAmount($amount);
            $lot->setInstockUnknown($unknown);
            $part->addPartLot($lot);
        }

        foreach ([['Voltage', 5.0, null, 'V'], ['Voltage', 9.0, null, 'V'], ['Tracked: Stock', null, '66496', ''],
                     ['Tracked: Text', null, 'Limited', ''], ['Untracked', 3.0, null, '']] as [$name, $typical, $text, $unit_symbol]) {
            $parameter = new PartParameter();
            $parameter->setName($name);
            $parameter->setValueTypical($typical);
            $parameter->setValueText($text ?? '');
            $parameter->setUnit($unit_symbol);
            $part->addParameter($parameter);
        }

        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }
}
