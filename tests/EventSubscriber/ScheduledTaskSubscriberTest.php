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

namespace App\Tests\EventSubscriber;

use App\Entity\PriceInformations\Currency;
use App\Services\System\ScheduledTaskRunner;
use App\Services\System\ScheduledTaskTracker;
use App\Services\Tools\ExchangeRateUpdater;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use App\Settings\SystemSettings\ScheduledTasksSettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Tests the whole chain from the schedule to the task, for the browser fallback and for the messenger consumer.
 */
#[Group('DB')]
final class ScheduledTaskSubscriberTest extends KernelTestCase
{
    private const string KEY = 'update_exchange_rates';

    private MockClock $clock;
    private int $updates = 0;
    private bool $fail = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock();
        Clock::set($this->clock);

        $updater = $this->createStub(ExchangeRateUpdater::class);
        $updater->method('update')->willReturnCallback(function (Currency $currency): Currency {
            ++$this->updates;
            return $this->fail ? throw new \RuntimeException('Not reachable') : $currency;
        });
        self::getContainer()->set(ExchangeRateUpdater::class, $updater);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $currency = (new Currency())->setName('Test');
        $currency->setIsoCode('XTS');
        $entityManager->persist($currency);
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRespectsSettings(bool $consumer): void
    {
        $settings = self::getContainer()->get(SettingsManagerInterface::class)->get(ScheduledTasksSettings::class);
        $tracker = self::getContainer()->get(ScheduledTaskTracker::class);
        $this->runTasks($consumer); //Starts the schedule

        $settings->exchangeRates = ScheduledTaskInterval::DISABLED;
        $this->clock->modify('+61 minutes');
        $this->runTasks($consumer);
        self::assertSame(0, $this->updates);
        self::assertNull($tracker->getState(self::KEY));

        $settings->exchangeRates = ScheduledTaskInterval::DAILY;
        $this->clock->modify('+61 minutes');
        $this->runTasks($consumer);
        $updates = $this->updates;
        self::assertGreaterThan(0, $updates);
        self::assertTrue($tracker->getState(self::KEY)?->isSuccessful());

        //Triggered again, but not due
        $this->clock->modify('+61 minutes');
        $this->runTasks($consumer);
        self::assertSame($updates, $this->updates);

        $this->fail = true;
        $this->clock->modify('+1 day');
        $this->runTasks($consumer);
        self::assertGreaterThan($updates, $this->updates);
        self::assertStringContainsString('Not reachable', (string) $tracker->getState(self::KEY)?->getError());
        self::assertStringStartsWith('No exchange rate', (string) $tracker->getState(self::KEY)?->getError());
    }

    private function runTasks(bool $consumer): void
    {
        if (!$consumer) {
            self::getContainer()->get(ScheduledTaskRunner::class)->runDueTasks();
            return;
        }

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $stop = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $stop);
        $receivers = self::getContainer()->get('messenger.receiver_locator');
        (new Worker([ScheduledTaskRunner::TRANSPORT_NAME => $receivers->get(ScheduledTaskRunner::TRANSPORT_NAME)],
            self::getContainer()->get(MessageBusInterface::class), $dispatcher))->run(['sleep' => 0]);
        $dispatcher->removeListener(WorkerRunningEvent::class, $stop);
    }
}
