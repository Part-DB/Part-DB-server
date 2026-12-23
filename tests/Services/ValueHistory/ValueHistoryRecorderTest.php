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
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Repository\PartValueHistoryRepository;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Services\ValueHistory\ValueHistoryRecorder;
use App\Services\ValueHistory\ValueHistorySample;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ValueHistoryRecorderTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ValueHistoryRecorder $recorder;
    private ValueHistorySettings $settings;
    private PartValueHistoryRepository $repository;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->recorder = self::getContainer()->get(ValueHistoryRecorder::class);
        $this->settings = self::getContainer()->get(ValueHistorySettings::class);
        $this->repository = $this->em->getRepository(PartValueHistoryEntry::class);
        $this->settings->metrics = ValueHistoryMetric::cases();
        $this->settings->parameters = 'Voltage';
        $this->settings->retentionDays = 730;
        $this->today = new \DateTimeImmutable('today 12:00', new \DateTimeZone('UTC'));
    }

    public function testRecordsTheCurrentValues(): void
    {
        $part = $this->createPart();

        $this->assertSame(4, $this->recorder->record($part, $this->today));

        $this->assertSame([
            'instock|total' => [$this->day(0) => 10.0],
            'parameter|Voltage' => [$this->day(0) => 5.0],
            'supplier_lead_time|'.$this->orderdetailSeries($part) => [$this->day(-1) => 84.0],
            'supplier_stock|'.$this->orderdetailSeries($part) => [$this->day(-1) => 1000.0],
        ], $this->history($part));
        $this->assertTrue($this->repository->hasHistory($part));
    }

    public function testUnchangedValuesAreNotRecordedAgain(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-1 day'));

        $this->assertSame(0, $this->recorder->record($part, $this->today));
    }

    public function testAChangedValueIsRecordedOnItsDay(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-2 days'));

        $this->setStock($part, 7.0);
        $this->assertSame(1, $this->recorder->record($part, $this->today));
        //A second change on the same day replaces the value of that day
        $this->setStock($part, 8.0);
        $this->assertSame(1, $this->recorder->record($part, $this->today->modify('+1 hour')));

        $this->assertSame([$this->day(-2) => 10.0, $this->day(0) => 8.0], $this->history($part)['instock|total']);
    }

    public function testEveryRetrievalOfTheSuppliersIsRecorded(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today);

        //Retrieved again, with the same values
        $orderdetail = $part->getOrderdetails()->first();
        $orderdetail->setAvailability(1000.0, 84, $this->today);
        $this->assertSame(2, $this->recorder->record($part, $this->today));

        $this->assertSame([$this->day(-1) => 1000.0, $this->day(0) => 1000.0],
            $this->history($part)['supplier_stock|'.$this->orderdetailSeries($part)]);
    }

    public function testAnOlderRetrievalDoesNotOverwriteANewerOne(): void
    {
        $part = $this->createPart();
        $orderdetail = $part->getOrderdetails()->first();
        $orderdetail->setAvailability(500.0, null, $this->today);
        $this->recorder->record($part, $this->today);

        $orderdetail->setAvailability(1.0, null, $this->today->modify('-3 days'));
        $this->recorder->record($part, $this->today);

        $this->assertSame([$this->day(0) => 500.0], $this->history($part)['supplier_stock|'.$this->orderdetailSeries($part)]);
    }

    public function testASeriesWithoutValueIsEnded(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-1 day'));

        foreach ($part->getParameters() as $parameter) {
            $part->removeParameter($parameter);
        }
        $this->recorder->record($part, $this->today);
        //It is only ended once
        $this->assertSame(0, $this->recorder->record($part, $this->today->modify('+1 day')));

        $this->assertSame([$this->day(-1) => 5.0, $this->day(0) => null], $this->history($part)['parameter|Voltage']);
    }

    public function testMetricsWhichAreNotRecordedAreNotEnded(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-1 day'));

        $this->settings->metrics = [ValueHistoryMetric::INSTOCK];
        $this->recorder->record($part, $this->today);

        $this->assertSame([$this->day(-1) => 5.0], $this->history($part)['parameter|Voltage']);
    }

    public function testNothingIsRecordedIfDisabled(): void
    {
        $part = $this->createPart();
        $this->settings->enabled = false;

        $this->assertSame(0, $this->recorder->record($part, $this->today));
        $this->assertFalse($this->repository->hasHistory($part));
    }

    public function testEntriesOlderThanTheRetentionTimeAreDeleted(): void
    {
        $this->settings->retentionDays = 30;
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-40 days'));
        $this->setStock($part, 1.0);
        $this->recorder->record($part, $this->today->modify('-20 days'));
        $this->setStock($part, 2.0);
        $this->recorder->record($part, $this->today);

        //The stock of 40 days ago was still valid at the start of the retention time, unlike the snapshot of the supplier
        $this->assertSame([$this->day(-40) => 10.0, $this->day(-20) => 1.0, $this->day(0) => 2.0], $this->history($part)['instock|total']);

        //It is deleted as soon as there is another value before the retention time
        $this->recorder->record($part, $this->today->modify('+15 days'));
        $this->assertSame([$this->day(-20) => 1.0, $this->day(0) => 2.0], $this->history($part)['instock|total']);
    }

    public function testAnUnchangedValueSurvivesTheRetentionTime(): void
    {
        $this->settings->retentionDays = 30;
        $part = $this->createPart();
        $orderdetail = $part->getOrderdetails()->first();
        $orderdetail->setAvailability(1000.0, 84, $this->today->modify('-40 days'));
        $this->recorder->record($part, $this->today->modify('-40 days'));
        $orderdetail->setAvailability(900.0, 84, $this->today);
        $this->recorder->record($part, $this->today);

        $history = $this->history($part);
        $this->assertSame([$this->day(-40) => 10.0], $history['instock|total']);
        $this->assertSame([$this->day(-40) => 5.0], $history['parameter|Voltage']);
        //The snapshots of the suppliers are only valid at the time they were retrieved
        $this->assertSame([$this->day(0) => 900.0], $history['supplier_stock|'.$this->orderdetailSeries($part)]);
    }

    public function testAnOlderRetrievalOfTheSameDayDoesNotOverwriteANewerOne(): void
    {
        $part = $this->createPart();
        $orderdetail = $part->getOrderdetails()->first();
        $orderdetail->setAvailability(500.0, null, $this->today);
        $this->recorder->record($part, $this->today);

        //E.g. another request, which still knows the availability retrieved an hour before
        $orderdetail->setAvailability(1.0, null, $this->today->modify('-1 hour'));
        $this->recorder->record($part, $this->today);

        $this->assertSame([$this->day(0) => 500.0], $this->history($part)['supplier_stock|'.$this->orderdetailSeries($part)]);
    }

    public function testAChangedUnitIsRecorded(): void
    {
        $part = $this->createPart();
        $part->getParameters()->first()->setUnit('V');
        $this->recorder->record($part, $this->today->modify('-1 day'));

        $part->getParameters()->first()->setUnit('mV');
        $this->assertSame(1, $this->recorder->record($part, $this->today));

        $units = [];
        foreach ($this->repository->findForPart($part) as $entry) {
            if ($entry->getMetric() === ValueHistoryMetric::PARAMETER) {
                $units[] = $entry->getUnit();
            }
        }
        $this->assertSame(['V', 'mV'], $units);
    }

    public function testATooLongUnitIsNotRecordedAgainAndAgain(): void
    {
        $part = $this->createPart();
        $part->getParameters()->first()->setUnit(str_repeat('x', 100));
        $this->recorder->record($part, $this->today->modify('-1 day'));

        $this->assertSame(0, $this->recorder->record($part, $this->today));
    }

    public function testTheStockChangedByAnotherRequestIsRecorded(): void
    {
        $part = $this->createPart();
        //Not known by the loaded part
        $this->em->getConnection()->update('part_lots', ['amount' => 25.0], ['id' => $part->getPartLots()->first()->getID()]);

        $this->recorder->record($part, $this->today);

        $this->assertSame([$this->day(0) => 25.0], $this->history($part)['instock|total']);
    }

    public function testTheHistoryIsKeptForeverWithoutRetentionTime(): void
    {
        $this->settings->retentionDays = 0;
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-4000 days'));
        $this->setStock($part, 1.0);
        $this->recorder->record($part, $this->today);

        $this->assertCount(2, $this->history($part)['instock|total']);
    }

    public function testAddPastValue(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today);
        $existing = $this->recorder->fetchExistingDays($part->getID());
        $sample = new ValueHistorySample(ValueHistoryMetric::INSTOCK, 'total', '', 3.0);

        $this->assertFalse($this->recorder->addPastValue($part->getID(), $sample, $this->today, $existing));
        $this->assertTrue($this->recorder->addPastValue($part->getID(), $sample, $this->today->modify('-5 days'), $existing));
        $this->assertFalse($this->recorder->addPastValue($part->getID(), $sample, $this->today->modify('-5 days'), $existing));
        $this->assertTrue($this->recorder->addPastValue($part->getID(), $sample, $this->today->modify('-6 days'), $existing, true));

        $this->assertSame([$this->day(-5) => 3.0, $this->day(0) => 10.0], $this->history($part)['instock|total']);
    }

    public function testFindForPartIncludesTheValueBeforeTheRange(): void
    {
        $part = $this->createPart();
        $this->recorder->record($part, $this->today->modify('-100 days'));
        $this->setStock($part, 1.0);
        $this->recorder->record($part, $this->today->modify('-50 days'));
        $this->setStock($part, 2.0);
        $this->recorder->record($part, $this->today->modify('-10 days'));

        $entries = array_filter($this->repository->findForPart($part, $this->today->modify('-30 days')),
            static fn(PartValueHistoryEntry $entry) => $entry->getMetric() === ValueHistoryMetric::INSTOCK);
        $values = array_map(static fn(PartValueHistoryEntry $entry) => $entry->getValue(), array_values($entries));

        $this->assertSame([1.0, 2.0], $values);
    }

    /**
     * Changes the stock of the part, without recording it.
     */
    private function setStock(Part $part, float $amount): void
    {
        $this->settings->enabled = false;
        $part->getPartLots()->first()->setAmount($amount);
        $this->em->flush();
        $this->settings->enabled = true;
    }

    private function day(int $offset): string
    {
        return $this->today->modify($offset.' days')->format('Y-m-d');
    }

    private function orderdetailSeries(Part $part): string
    {
        return 'orderdetail:'.$part->getOrderdetails()->first()->getID();
    }

    /**
     * @return array<string, array<string, ?float>>
     */
    private function history(Part $part): array
    {
        $history = [];
        foreach ($this->repository->findForPart($part) as $entry) {
            $history[$entry->getMetric()->value.'|'.$entry->getSeries()][$entry->getDay()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')] = $entry->getValue();
        }
        ksort($history);

        return $history;
    }

    private function createPart(): Part
    {
        //The part is recorded by the test, not when it is saved
        $this->settings->enabled = false;

        $supplier = new Supplier();
        $supplier->setName('Recorder supplier');
        $this->em->persist($supplier);

        $part = new Part();
        $part->setName('Recorder test part');
        $part->setCategory($this->em->find(Category::class, 1));

        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setSupplierpartnr('R-1');
        $orderdetail->setAvailability(1000.0, 84, $this->today->modify('-1 day'));
        $part->addOrderdetail($orderdetail);

        $lot = new PartLot();
        $lot->setAmount(10.0);
        $part->addPartLot($lot);

        $parameter = new PartParameter();
        $parameter->setName('Voltage');
        $parameter->setValueTypical(5.0);
        $part->addParameter($parameter);

        $this->em->persist($part);
        $this->em->flush();
        $this->settings->enabled = true;

        return $part;
    }
}
