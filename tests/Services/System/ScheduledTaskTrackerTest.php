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

namespace App\Tests\Services\System;

use App\Entity\PriceInformations\Currency;
use App\Scheduler\AsConfigurableTask;
use App\Services\System\ScheduledTaskTracker;
use App\Settings\SystemSettings\LocalizationSettings;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use App\Settings\SystemSettings\ScheduledTasksSettings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Jbtronics\SettingsBundle\Manager\SettingsHydratorInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

#[Group('DB')]
final class ScheduledTaskTrackerTest extends KernelTestCase
{
    private MockClock $clock;
    private ScheduledTaskTracker $tracker;
    private int $executed = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-01-01 12:00:00');
        $this->tracker = new ScheduledTaskTracker(self::getContainer()->get(ManagerRegistry::class),
            self::getContainer()->get(SettingsManagerInterface::class), self::getContainer()->get(SettingsHydratorInterface::class),
            self::getContainer()->get(MetadataManagerInterface::class), $this->clock);
    }

    public function testDisabledTaskIsNeverExecuted(): void
    {
        self::assertFalse($this->runTask(ScheduledTaskInterval::DISABLED));
        self::assertSame(0, $this->executed);
        self::assertNull($this->tracker->getState('test'));
    }

    #[TestWith([ScheduledTaskInterval::DAILY, 1])]
    #[TestWith([ScheduledTaskInterval::WEEKLY, 7])]
    #[TestWith([ScheduledTaskInterval::MONTHLY, 30])]
    public function testRespectsInterval(ScheduledTaskInterval $interval, int $days): void
    {
        //A newly enabled task is executed directly
        self::assertTrue($this->runTask($interval));
        self::assertFalse($this->runTask($interval));

        $this->clock->modify('+'.$days.' days -1 hour');
        self::assertFalse($this->runTask($interval));

        //A bit too early, as the triggers are not perfectly regular
        $this->clock->modify('+59 minutes');
        self::assertTrue($this->runTask($interval));
        self::assertSame(2, $this->executed);
    }

    public function testShorterIntervalIsUsedDirectly(): void
    {
        self::assertTrue($this->runTask(ScheduledTaskInterval::MONTHLY));
        $this->clock->modify('+2 days');
        self::assertFalse($this->runTask(ScheduledTaskInterval::MONTHLY));
        self::assertTrue($this->runTask(ScheduledTaskInterval::DAILY));
    }

    public function testFailedTaskIsRepeatedAfterOneDay(): void
    {
        $this->tracker->saveRun('test', $this->clock->now(), 5, 'Not reachable');

        $state = $this->tracker->getState('test');
        self::assertNotNull($state);
        self::assertFalse($state->isSuccessful());
        self::assertSame('Not reachable', $state->getError());
        self::assertSame('2026-01-01 12:00:00', $state->getLastRun()->format('Y-m-d H:i:s'));

        $this->clock->modify('+1 hour');
        self::assertFalse($this->runTask(ScheduledTaskInterval::MONTHLY));
        $this->clock->modify('+1 day');
        self::assertTrue($this->runTask(ScheduledTaskInterval::MONTHLY));

        self::assertTrue($this->tracker->getState('test')->isSuccessful());
        $this->clock->modify('+1 day');
        self::assertFalse($this->runTask(ScheduledTaskInterval::MONTHLY));
    }

    public function testFailureWithClosedEntityManagerIsSaved(): void
    {
        $manager = self::getContainer()->get(ManagerRegistry::class)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $manager->close();
        $this->tracker->saveRun('test', $this->clock->now(), 5, 'Flush failed');

        self::assertSame('Flush failed', $this->tracker->getState('test')?->getError());
    }

    public function testUnfinishedChangesOfFailedTaskAreNotSaved(): void
    {
        $currency = (new Currency())->setName('Unfinished');
        $currency->setIsoCode('XTS');
        self::getContainer()->get(ManagerRegistry::class)->getManager()->persist($currency);
        $this->tracker->saveRun('test', $this->clock->now(), 5, 'Failed');

        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Currency::class)->findOneBy(['name' => 'Unfinished']));
    }

    public function testRunInTheFutureDoesNotBlockTheTask(): void
    {
        self::assertTrue($this->runTask(ScheduledTaskInterval::DAILY));
        $this->clock->modify('-1 year');
        self::assertTrue($this->runTask(ScheduledTaskInterval::DAILY));
    }

    public function testWrongPropertyTypeIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->tracker->isDue(new AsConfigurableTask('test', LocalizationSettings::class, 'locale'));
    }

    private function runTask(ScheduledTaskInterval $interval): bool
    {
        self::getContainer()->get(SettingsManagerInterface::class)->get(ScheduledTasksSettings::class)->exchangeRates = $interval;
        if (!$this->tracker->isDue(new AsConfigurableTask('test', ScheduledTasksSettings::class, 'exchangeRates'))) {
            return false;
        }

        ++$this->executed;
        $this->tracker->saveRun('test', $this->clock->now(), 5, null);

        return true;
    }
}
