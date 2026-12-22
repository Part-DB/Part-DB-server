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

namespace App\Tests\Command\ValueHistory;

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Services\ValueHistory\ValueHistoryRecorder;
use App\Services\ValueHistory\ValueHistorySample;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportValueHistoryFromLogCommandTest extends KernelTestCase
{
    private CommandTester $commandTester;
    private EntityManagerInterface $em;
    private ValueHistorySettings $settings;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->commandTester = new CommandTester((new Application(self::$kernel))->find('partdb:value-history:import-from-log'));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->settings = self::getContainer()->get(ValueHistorySettings::class);
        $this->settings->metrics = ValueHistoryMetric::cases();
        $this->settings->parameters = 'Tracked: *';
        //The history is only written by the command here
        $this->settings->enabled = false;
        $this->today = new \DateTimeImmutable('today 03:00', new \DateTimeZone('UTC'));
    }

    public function testReconstructsTheStockOfTheSuppliers(): void
    {
        $part = $this->createPartWithSupplierLog();

        $this->execute(['--metric' => ['supplier_stock']]);

        $this->assertSame([
            $this->day(-5) => 100.0,
            //Only the time changed on this day, so the stock stayed the same
            $this->day(-4) => 100.0,
            $this->day(-3) => 200.0,
            $this->day(-1) => 300.0,
        ], $this->history($part, ValueHistoryMetric::SUPPLIER_STOCK));
    }

    public function testReconstructsTheOwnStock(): void
    {
        $part = $this->createPart();
        $lot = $this->addLot($part, 21.0);
        $other = $this->addLot($part, 5.0);
        $this->em->flush();
        //The other lot exists for a long time, without any changes
        $this->deleteLogs([$lot->getID(), $other->getID()]);

        $created = new ElementCreatedLogEntry($lot);
        $created->setTimestamp($this->today->modify('-6 days'));
        $this->em->persist($created);
        $this->logEdit($lot, -5, ['amount' => 10.0], ['amount' => 30.0]);
        //A withdrawal is logged twice: as stock change and as edit of the lot
        $withdrawal = PartStockChangedLogEntry::withdraw($lot, 30.0, 21.0, 26.0, 'Test');
        $withdrawal->setTimestamp($this->today->modify('-3 days'));
        $this->em->persist($withdrawal);
        $this->logEdit($lot, -3, ['amount' => 30.0], ['amount' => 21.0]);
        //Other changes of the lot are ignored
        $this->logEdit($lot, -2, ['description' => ''], ['description' => 'Box']);
        $this->em->flush();

        $this->execute(['--metric' => ['instock']]);

        $this->assertSame([
            //The new lot with 10, and the other lot
            $this->day(-6) => 15.0,
            $this->day(-5) => 35.0,
            $this->day(-3) => 26.0,
        ], $this->history($part, ValueHistoryMetric::INSTOCK));
    }

    public function testLotsAreNotCountedWhileTheirAmountWasUnknown(): void
    {
        $part = $this->createPart();
        $counted = $this->addLot($part, 5.0);
        $unknown = $this->addLot($part, 100.0);
        $unknown->setInstockUnknown(true);
        $this->em->flush();
        $this->deleteLogs([$counted->getID(), $unknown->getID()]);

        //A stocktake: the amount was not known before
        $stocktake = PartStockChangedLogEntry::stocktake($counted, 1.0, 5.0, 5.0, 'Test');
        $stocktake->setTimestamp($this->today->modify('-6 days'));
        $this->em->persist($stocktake);
        $this->logEdit($counted, -6, ['amount' => 1.0, 'instock_unknown' => true], ['amount' => 5.0, 'instock_unknown' => false]);
        //The other lot is unknown only since 3 days ago, its amount did not change
        $this->logEdit($unknown, -8, ['amount' => 50.0], ['amount' => 100.0]);
        $this->logEdit($unknown, -3, ['instock_unknown' => false], ['instock_unknown' => true]);
        $this->em->flush();

        $this->execute(['--metric' => ['instock']]);

        $this->assertSame([
            $this->day(-8) => 100.0,
            $this->day(-6) => 105.0,
            $this->day(-3) => 5.0,
        ], $this->history($part, ValueHistoryMetric::INSTOCK));
    }

    public function testExpiredLotsAreNotCounted(): void
    {
        $part = $this->createPart();
        $lot = $this->addLot($part, 5.0);
        $expiring = $this->addLot($part, 10.0);
        $expiring->setExpirationDate($this->today->modify('-4 days'));
        $this->em->flush();
        $this->deleteLogs([$lot->getID(), $expiring->getID()]);

        $this->logEdit($lot, -6, ['amount' => 1.0], ['amount' => 3.0]);
        $this->logEdit($lot, -2, ['amount' => 3.0], ['amount' => 5.0]);
        $this->em->flush();

        $this->execute(['--metric' => ['instock']]);

        $this->assertSame([
            $this->day(-6) => 13.0,
            //The lot expired
            $this->day(-4) => 3.0,
            $this->day(-2) => 5.0,
        ], $this->history($part, ValueHistoryMetric::INSTOCK));
    }

    public function testAParameterWithoutNumericValueEndsThePreviousValue(): void
    {
        $part = $this->createPart();
        $tracked = $this->addParameter($part, 'Tracked: Stock', '80');
        $this->em->flush();
        $this->em->getConnection()->update('parameters', ['datetime_added' => $this->today->modify('-10 days')], ['id' => $tracked->getID()],
            ['datetime_added' => Types::DATETIME_IMMUTABLE]);
        $this->logEdit($tracked, -8, ['value_text' => 'Unknown'], ['value_text' => '100']);
        $this->logEdit($tracked, -5, ['value_text' => '100'], ['value_text' => 'On request']);
        $this->logEdit($tracked, -2, ['value_text' => 'On request'], ['value_text' => '80']);
        $this->em->flush();

        $this->execute(['--metric' => ['parameter']]);

        //Before the first value, there is nothing to end
        $this->assertSame([
            $this->day(-8) => 100.0,
            $this->day(-5) => null,
            $this->day(-2) => 80.0,
        ], $this->history($part, ValueHistoryMetric::PARAMETER));
    }

    public function testReconstructsTheRecordedParameters(): void
    {
        $part = $this->createPart();
        $tracked = $this->addParameter($part, 'Tracked: Stock', '80');
        $this->addParameter($part, 'Untracked', '5');
        $this->em->flush();
        $this->em->getConnection()->update('parameters', ['datetime_added' => $this->today->modify('-10 days')], ['id' => $tracked->getID()],
            ['datetime_added' => Types::DATETIME_IMMUTABLE]);
        $this->logEdit($tracked, -4, ['value_text' => '120'], ['value_text' => '100']);
        $this->logEdit($tracked, -2, ['value_text' => '100'], ['value_text' => '80']);
        $this->em->flush();

        $this->execute(['--metric' => ['parameter']]);

        $this->assertSame([
            //The value it was created with
            $this->day(-10) => 120.0,
            $this->day(-4) => 100.0,
            $this->day(-2) => 80.0,
        ], $this->history($part, ValueHistoryMetric::PARAMETER));
    }

    public function testDoesNotChangeExistingEntriesAndCanBeRepeated(): void
    {
        $part = $this->createPartWithSupplierLog();
        $existing = [];
        $orderdetail = $part->getOrderdetails()->first();
        self::getContainer()->get(ValueHistoryRecorder::class)->addPastValue($part->getID(),
            new ValueHistorySample(ValueHistoryMetric::SUPPLIER_STOCK, 'orderdetail:'.$orderdetail->getID(), 'Existing', 999.0),
            $this->today->modify('-3 days'), $existing);

        $this->execute([]);
        $this->execute([]);

        $history = $this->history($part, ValueHistoryMetric::SUPPLIER_STOCK);
        $this->assertCount(4, $history);
        $this->assertSame(999.0, $history[$this->day(-3)]);
    }

    public function testDryRunCreatesNothing(): void
    {
        $part = $this->createPartWithSupplierLog();

        $this->execute(['--dry-run' => true]);

        $this->assertStringContainsString('supplier_stock: 4 entries', $this->commandTester->getDisplay());
        $this->assertSame([], $this->history($part, ValueHistoryMetric::SUPPLIER_STOCK));
    }

    public function testOnlyTheRecordedMetricsAreImportedByDefault(): void
    {
        $part = $this->createPartWithSupplierLog();
        $this->settings->metrics = [ValueHistoryMetric::INSTOCK];

        $this->execute([]);

        $this->assertSame([], $this->history($part, ValueHistoryMetric::SUPPLIER_STOCK));
    }

    public function testRejectsMetricsWhichCanNotBeImported(): void
    {
        $this->settings->enabled = true;
        $this->commandTester->execute(['--metric' => ['supplier_price']]);

        $this->assertSame(Command::INVALID, $this->commandTester->getStatusCode());
    }

    private function execute(array $options): void
    {
        $this->settings->enabled = true;
        $this->commandTester->execute($options);
        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode(), $this->commandTester->getDisplay());
    }

    private function createPart(): Part
    {
        $part = new Part();
        $part->setName('Log import test part');
        $part->setCategory($this->em->find(Category::class, 1));
        $this->em->persist($part);

        return $part;
    }

    private function addLot(Part $part, float $amount): PartLot
    {
        $lot = new PartLot();
        $lot->setAmount($amount);
        $part->addPartLot($lot);

        return $lot;
    }

    private function addParameter(Part $part, string $name, string $text): PartParameter
    {
        $parameter = new PartParameter();
        $parameter->setName($name);
        $parameter->setValueText($text);
        $part->addParameter($parameter);

        return $parameter;
    }

    private function createPartWithSupplierLog(): Part
    {
        $supplier = new Supplier();
        $supplier->setName('Log import test supplier');
        $this->em->persist($supplier);

        $part = $this->createPart();
        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setSupplierpartnr('LOG-1');
        $orderdetail->setAvailability(300.0, null, $this->today->modify('-1 day'));
        $part->addOrderdetail($orderdetail);
        $this->em->flush();

        //The log entries the updates from the info provider wrote
        $this->logStock($orderdetail, -5, ['available_amount' => null], ['available_amount' => 100.0]);
        $this->logStock($orderdetail, -4, [], []);
        $this->logStock($orderdetail, -3, ['available_amount' => 100.0], ['available_amount' => 200.0]);
        $this->logStock($orderdetail, -1, ['available_amount' => 200.0], ['available_amount' => 300.0]);
        //Changes of other fields are ignored
        $this->logEdit($orderdetail, 0, ['supplierpartnr' => 'OLD'], ['supplierpartnr' => 'LOG-1']);
        $this->em->flush();

        return $part;
    }

    private function logStock(Orderdetail $orderdetail, int $days, array $old, array $new): void
    {
        $time = $this->today->modify($days.' days');
        $this->logEdit($orderdetail, $days, $old + ['available_amount_updated_at' => $this->serializedDate($time->modify('-1 day'))],
            $new + ['available_amount_updated_at' => $this->serializedDate($time)]);
    }

    private function logEdit(AbstractDBElement $element, int $days, array $old, array $new): void
    {
        $entry = new ElementEditedLogEntry($element);
        $entry->setTimestamp($this->today->modify($days.' days'));
        $entry->setOldData($old)->setNewData($new);
        $this->em->persist($entry);
    }

    /**
     * @param  int[]  $lot_ids
     */
    private function deleteLogs(array $lot_ids): void
    {
        $this->em->createQuery('DELETE FROM '.AbstractLogEntry::class.' log WHERE log.target_type = 13 AND log.target_id IN (:ids)')
            ->setParameter('ids', $lot_ids)->execute();
    }

    /**
     * Dates are stored in the event log as serialized DateTime objects.
     */
    private function serializedDate(\DateTimeImmutable $time): array
    {
        return ['date' => $time->format('Y-m-d H:i:s.u'), 'timezone_type' => 3, 'timezone' => 'UTC'];
    }

    private function day(int $offset): string
    {
        return $this->today->modify($offset.' days')->format('Y-m-d');
    }

    /**
     * @return array<string, ?float>
     */
    private function history(Part $part, ValueHistoryMetric $metric): array
    {
        $result = [];
        foreach ($this->em->getRepository(PartValueHistoryEntry::class)->findForPart($part) as $entry) {
            if ($entry->getMetric() === $metric) {
                $result[$entry->getDay()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')] = $entry->getValue();
            }
        }

        return $result;
    }
}
