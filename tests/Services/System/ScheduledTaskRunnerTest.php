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

use App\Services\LogSystem\RequestContextHelper;
use App\Services\System\ScheduledTaskRunner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use App\Services\Misc\ConsoleInfoHelper;

final class ScheduledTaskRunnerTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $cache;
    private LockFactory $lockFactory;
    private TokenStorage $tokenStorage;
    private int $executed = 0;
    private int $cleared = 0;
    private bool $fail = false;
    private EventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-01 12:00:00');
        $this->cache = new ArrayAdapter();
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->tokenStorage = new TokenStorage();
        $this->eventDispatcher = new EventDispatcher();
    }

    public function testRunsOnlyDueTasks(): void
    {
        $this->tokenStorage->setToken(new NullToken());

        //The first run only starts the schedule
        self::assertSame(0, $this->createRunner()->runDueTasks());
        self::assertNotNull($this->tokenStorage->getToken());
        self::assertSame(0, $this->cleared);

        $this->clock->modify('+25 hours');
        self::assertSame(1, $this->createRunner()->runDueTasks());
        self::assertSame(1, $this->executed);
        //Unsaved changes and the user of the request must not leak into the task
        self::assertSame(1, $this->cleared);
        self::assertNull($this->tokenStorage->getToken());

        //The state is shared between different processes
        self::assertSame(0, $this->createRunner()->runDueTasks());

        //Missed runs are only executed once
        $this->clock->modify('+10 days');
        self::assertSame(1, $this->createRunner()->runDueTasks());
    }

    public function testSameInstanceCanBeUsedMultipleTimes(): void
    {
        $runner = $this->createRunner();
        self::assertSame(0, $runner->runDueTasks());
        $this->clock->modify('+25 hours');
        self::assertSame(1, $runner->runDueTasks());
        self::assertSame(0, $runner->runDueTasks());
        $this->clock->modify('+25 hours');
        self::assertSame(1, $runner->runDueTasks());
    }

    public function testDoesNothingIfLockedByOtherProcess(): void
    {
        $this->createRunner()->runDueTasks();
        $this->clock->modify('+25 hours');

        $lock = $this->lockFactory->createLock('scheduler_default');
        self::assertTrue($lock->acquire());
        self::assertSame(0, $this->createRunner()->runDueTasks());

        $lock->release();
        self::assertSame(1, $this->createRunner()->runDueTasks());
        //The lock is released afterward
        self::assertTrue($lock->acquire());
    }

    public function testFailingTaskIsNotThrownAndNotRepeated(): void
    {
        $this->createRunner()->runDueTasks();
        $this->clock->modify('+25 hours');

        $this->fail = true;
        self::assertSame(1, $this->createRunner()->runDueTasks());
        self::assertSame(0, $this->createRunner()->runDueTasks());
        self::assertSame(1, $this->executed);
    }

    public function testCancelledTaskIsNotExecuted(): void
    {
        $this->createRunner()->runDueTasks();
        $this->clock->modify('+25 hours');

        $this->eventDispatcher->addListener(PreRunEvent::class, static fn (PreRunEvent $event) => $event->shouldCancel(true));
        $this->eventDispatcher->addListener(PostRunEvent::class, static fn () => self::fail('A cancelled task has no result'));
        self::assertSame(0, $this->createRunner()->runDueTasks());
        self::assertSame(0, $this->executed);
    }

    public function testDispatchesResultEvents(): void
    {
        $events = [];
        foreach ([PreRunEvent::class, PostRunEvent::class, FailureEvent::class] as $class) {
            $this->eventDispatcher->addListener($class, static function (object $event) use (&$events): void {
                $events[] = $event::class;
            });
        }
        $this->createRunner()->runDueTasks();
        self::assertSame([], $events);

        $this->clock->modify('+25 hours');
        $this->createRunner()->runDueTasks();
        self::assertSame([PreRunEvent::class, PostRunEvent::class], $events);

        $events = [];
        $this->fail = true;
        $this->clock->modify('+25 hours');
        $this->createRunner()->runDueTasks();
        self::assertSame([PreRunEvent::class, FailureEvent::class], $events);
    }

    private function createRunner(): ScheduledTaskRunner
    {
        $schedule = (new Schedule())
            ->add(RecurringMessage::every('1 day', new \stdClass()))
            ->stateful($this->cache)
            ->lock($this->lockFactory->createLock('scheduler_default'))
            ->processOnlyLastMissedRun(true);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (Envelope $envelope): Envelope {
            ++$this->executed;
            if ($this->fail) {
                throw new \RuntimeException('Failed');
            }
            return $envelope;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('clear')->willReturnCallback(function (): void {
            ++$this->cleared;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($entityManager);

        return new ScheduledTaskRunner($schedule, $bus, $this->clock, $registry, $this->tokenStorage,
            new RequestContextHelper(new RequestStack(), new ConsoleInfoHelper()), $this->eventDispatcher, new NullLogger());
    }
}
