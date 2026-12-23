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

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\UserSystem\User;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Services\ValueHistory\ValueHistoryRecorder;
use App\Services\ValueHistory\ValueHistorySample;
use App\Settings\BehaviorSettings\ValueHistoryChartPosition;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group("slow")]
#[Group("DB")]
final class ValueHistoryControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        //The kernel must not be rebooted between the requests, otherwise the changed settings are lost
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->today = new \DateTimeImmutable('today 12:00', new \DateTimeZone('UTC'));
        $this->changeSettings(static function (ValueHistorySettings $settings): void {
            $settings->enabled = true;
            $settings->metrics = ValueHistoryMetric::cases();
            $settings->chartPosition = ValueHistoryChartPosition::TAB;
        });
    }

    /**
     * Changes the settings and saves them: the services (and with them the loaded settings) are reset between two
     * requests, so a change only in memory would be lost for the second request.
     * @param  \Closure(ValueHistorySettings): void  $change
     */
    private function changeSettings(\Closure $change): void
    {
        $manager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $manager->get(ValueHistorySettings::class);
        $change($settings);
        $manager->save($settings);
    }

    public function testReturnsTheHistoryGroupedByMetric(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $data = $this->getJson($part, '');

        $this->assertSame($this->today->format('Y-m-d'), $data['to']);
        $this->assertNull($data['from']);
        $groups = array_column($data['groups'], null, 'id');
        $this->assertSame(['instock', 'parameter:Voltage', 'supplier_lead_time', 'supplier_stock'], array_keys($groups));

        $stock = $groups['supplier_stock'];
        $this->assertSame('sum', $stock['aggregation']);
        $this->assertTrue($stock['sampled']);
        $this->assertCount(2, $stock['series']);
        $mouser = array_column($stock['series'], null, 'label')['History Mouser (M-1)'];
        $this->assertEquals([[$this->day(-60), 500], [$this->day(0), 0]], $mouser['points']);

        //The lead time is given in weeks
        $this->assertEquals([[$this->day(0), 12]], $groups['supplier_lead_time']['series'][0]['points']);
        $this->assertSame('weeks', $groups['supplier_lead_time']['unit']);

        //Each parameter is a group on its own
        $this->assertSame('Voltage', $groups['parameter:Voltage']['label']);
        $this->assertSame('V', $groups['parameter:Voltage']['unit']);
        $this->assertNull($groups['parameter:Voltage']['aggregation']);
        $this->assertFalse($groups['parameter:Voltage']['sampled']);
    }

    public function testTheValueBeforeTheRangeIsIncluded(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $data = $this->getJson($part, '?days=30');

        $this->assertSame($this->today->modify('-30 days')->format('Y-m-d'), $data['from']);
        $groups = array_column($data['groups'], null, 'id');
        //The value of 60 days ago is still valid at the start of the range
        $this->assertEquals([[$this->day(-60), 5]], $groups['parameter:Voltage']['series'][0]['points']);
    }

    public function testACustomRangeCanBeRequested(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $data = $this->getJson($part, '?from='.$this->day(-70).'&to='.$this->day(-50));

        $this->assertSame($this->day(-70), $data['from']);
        $this->assertSame($this->day(-50), $data['to']);
        $groups = array_column($data['groups'], null, 'id');
        $this->assertArrayNotHasKey('supplier_lead_time', $groups);
        $this->assertCount(1, $groups['supplier_stock']['series'][0]['points']);
    }

    public function testTheHistoryCanBeDownloadedAsCsv(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $this->client->request('GET', sprintf('/en/part/%d/value_history.csv', $part->getID()));

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $lines = explode("\n", trim((string) $this->client->getResponse()->getContent()));
        $this->assertSame("\u{FEFF}date;value;series;unit;metric", $lines[0]);
        $this->assertContains($this->day(-60).';5;Voltage;V;Voltage', $lines);
        $this->assertContains($this->day(0).';0;"History Mouser (M-1)";;"Stock of the suppliers"', $lines);
    }

    public function testValuesWithDifferentUnitsAreShownSeparately(): void
    {
        $part = $this->createPartWithHistory();
        $recorder = self::getContainer()->get(ValueHistoryRecorder::class);
        $existing = [];
        foreach ([[-50, 5000.0, 'mV'], [-40, null, 'mV'], [-30, 6000.0, 'mV']] as [$day, $value, $unit]) {
            $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::PARAMETER, 'Voltage', 'Voltage', $value, $unit),
                $this->today->modify($day.' days'), $existing);
        }
        $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::PARAMETER, 'Voltage', 'Voltage', 7.0, 'V'),
            $this->today->modify('-20 days'), $existing);
        $this->login('admin');

        $groups = array_column($this->getJson($part, '')['groups'], null, 'id');

        //The current unit keeps the ID, so that it stays selected in the chart
        $this->assertSame('V', $groups['parameter:Voltage']['unit']);
        $this->assertSame('Voltage', $groups['parameter:Voltage']['label']);
        //Each value ends, where the one with the other unit starts
        $this->assertEquals([[$this->day(-60), 5], [$this->day(-50), null], [$this->day(-20), 7]],
            array_slice($groups['parameter:Voltage']['series'][0]['points'], 0, 3));
        $this->assertSame('mV', $groups['parameter:Voltage|mV']['unit']);
        $this->assertSame('Voltage (mV)', $groups['parameter:Voltage|mV']['label']);
        $this->assertEquals([[$this->day(-50), 5000], [$this->day(-40), null], [$this->day(-30), 6000], [$this->day(-20), null]],
            $groups['parameter:Voltage|mV']['series'][0]['points']);
    }

    public function testThePricesContainTheirQuantity(): void
    {
        $part = $this->createPartWithHistory();
        $recorder = self::getContainer()->get(ValueHistoryRecorder::class);
        $existing = [];
        foreach (['1' => 0.5, '100' => 0.25] as $quantity => $price) {
            $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::SUPPLIER_PRICE, 'orderdetail:1:'.$quantity,
                'Mouser @ '.$quantity, $price, 'EUR'), $this->today, $existing);
        }
        $this->login('admin');

        $groups = array_column($this->getJson($part, '')['groups'], null, 'id');

        $this->assertSame(['1', '100'], array_column($groups['supplier_price']['series'], 'variant'));
        $this->assertSame('', $groups['supplier_stock']['series'][0]['variant']);
    }

    public function testFormulasAreEscapedInTheCsvFile(): void
    {
        $part = $this->createPartWithHistory();
        $existing = [];
        self::getContainer()->get(ValueHistoryRecorder::class)->addPastValue($part->getID(),
            new ValueHistorySample(ValueHistoryMetric::PARAMETER, '=1+1', '=1+1', -5.0, '@SUM(1)'), $this->today, $existing);
        $this->login('admin');

        $this->client->request('GET', sprintf('/en/part/%d/value_history.csv', $part->getID()));

        $lines = explode("\n", trim((string) $this->client->getResponse()->getContent()));
        //The numbers are not changed
        $this->assertContains($this->day(0).";-5;'=1+1;'@SUM(1);'=1+1", $lines);
    }

    public function testTheHistoryRequiresReadPermission(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('noread');

        $this->client->request('GET', sprintf('/en/part/%d/value_history', $part->getID()));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testThePartPageShowsTheChartInAnOwnTab(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $this->client->request('GET', sprintf('/en/part/%d', $part->getID()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#value_history-tab');
        $this->assertSelectorExists('#value_history [data-controller="elements--value-history-chart"]');
        //The lead time is shown in the shopping information
        $this->assertSelectorTextContains('#suppliers', '12 weeks');

        //Not for parts without history
        $this->client->request('GET', '/en/part/1');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#value_history-tab');
        $this->assertSelectorNotExists('[data-controller="elements--value-history-chart"]');
    }

    public function testTheChartCanBeShownBelowTheShoppingInformationOrNotAtAll(): void
    {
        $part = $this->createPartWithHistory();
        $this->login('admin');

        $this->changeSettings(static fn (ValueHistorySettings $settings) => $settings->chartPosition = ValueHistoryChartPosition::SUPPLIERS);
        $this->client->request('GET', sprintf('/en/part/%d', $part->getID()));
        $this->assertSelectorNotExists('#value_history-tab');
        $this->assertSelectorExists('#suppliers [data-controller="elements--value-history-chart"]');

        $this->changeSettings(static fn (ValueHistorySettings $settings) => $settings->chartPosition = ValueHistoryChartPosition::HIDDEN);
        $this->client->request('GET', sprintf('/en/part/%d', $part->getID()));
        $this->assertSelectorNotExists('[data-controller="elements--value-history-chart"]');
    }

    private function getJson(Part $part, string $query): array
    {
        $this->client->request('GET', sprintf('/en/part/%d/value_history%s', $part->getID(), $query));
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function day(int $offset): string
    {
        return $this->today->modify($offset.' days')->format('Y-m-d');
    }

    private function createPartWithHistory(): Part
    {
        $settings = self::getContainer()->get(ValueHistorySettings::class);
        $settings->enabled = false;
        $settings->parameters = 'Voltage';

        $part = new Part();
        $part->setName('Value history test part');
        $part->setCategory($this->em->find(Category::class, 1));
        foreach (['History Mouser' => 'M-1', 'History Digikey' => 'D-1'] as $name => $number) {
            $supplier = new Supplier();
            $supplier->setName($name);
            $this->em->persist($supplier);
            $orderdetail = new Orderdetail();
            $orderdetail->setSupplier($supplier);
            $orderdetail->setSupplierpartnr($number);
            $orderdetail->setAvailability($name === 'History Mouser' ? 0.0 : 20.0, $name === 'History Mouser' ? 84 : null, $this->today);
            $part->addOrderdetail($orderdetail);
        }
        $lot = new PartLot();
        $lot->setAmount(3.0);
        $part->addPartLot($lot);
        $parameter = new PartParameter();
        $parameter->setName('Voltage');
        $parameter->setValueTypical(5.0);
        $parameter->setUnit('V');
        $part->addParameter($parameter);
        $this->em->persist($part);
        $this->em->flush();
        $settings->enabled = true;

        $recorder = self::getContainer()->get(ValueHistoryRecorder::class);
        $existing = [];
        foreach ($part->getOrderdetails() as $orderdetail) {
            $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::SUPPLIER_STOCK,
                'orderdetail:'.$orderdetail->getID(), $orderdetail->getSupplier()->getName().' ('.$orderdetail->getSupplierPartNr().')', 500.0),
                $this->today->modify('-60 days'), $existing);
        }
        $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::PARAMETER, 'Voltage', 'Voltage', 5.0, 'V'),
            $this->today->modify('-60 days'), $existing);
        $recorder->addPastValue($part->getID(), new ValueHistorySample(ValueHistoryMetric::INSTOCK, 'total', '', 3.0),
            $this->today->modify('-60 days'), $existing);
        $recorder->record($part, $this->today);

        return $part;
    }

    private function login(string $username): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['name' => $username]);
        $this->assertNotNull($user);
        $this->client->loginUser($user);
    }
}
