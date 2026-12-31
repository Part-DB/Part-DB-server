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

use App\EventSubscriber\ScheduledTasksBrowserFallbackSubscriber;
use App\Services\System\ScheduledTaskRunner;
use App\Services\System\UpdateExecutor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

final class ScheduledTasksBrowserFallbackSubscriberTest extends TestCase
{
    private int $runs = 0;

    public function testChecksOnlyOnceInAWhile(): void
    {
        $cache = new ArrayAdapter();
        $this->terminate($this->createSubscriber($cache));
        $this->terminate($this->createSubscriber($cache));

        self::assertSame(1, $this->runs);
    }

    public function testDisabled(): void
    {
        $this->terminate($this->createSubscriber(new ArrayAdapter(), enabled: false));
        self::assertSame(0, $this->runs);
    }

    public function testMaintenanceMode(): void
    {
        $this->terminate($this->createSubscriber(new ArrayAdapter(), maintenance: true));
        self::assertSame(0, $this->runs);
    }

    public function testErrorsAreNotThrown(): void
    {
        $this->terminate($this->createSubscriber(new ArrayAdapter(), exception: new \RuntimeException('Failed')));
        self::assertSame(1, $this->runs);
    }

    public function testSkippedIfConsumerIsActive(): void
    {
        $subscriber = $this->createSubscriber(new ArrayAdapter());
        $subscriber->onWorkerActive($this->createWorkerEvent('scheduler_default'));
        $this->terminate($subscriber);
        self::assertSame(0, $this->runs);
    }

    public function testNotSkippedIfConsumerHandlesOtherTransport(): void
    {
        $subscriber = $this->createSubscriber(new ArrayAdapter());
        $subscriber->onWorkerActive($this->createWorkerEvent('async'));
        $this->terminate($subscriber);
        self::assertSame(1, $this->runs);
    }

    private function createWorkerEvent(string $transport): WorkerStartedEvent
    {
        return new WorkerStartedEvent(new Worker(
            [$transport => $this->createStub(ReceiverInterface::class)],
            $this->createStub(MessageBusInterface::class)
        ));
    }

    private function terminate(ScheduledTasksBrowserFallbackSubscriber $subscriber): void
    {
        $subscriber->onTerminate(new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response()));
    }

    private function createSubscriber(ArrayAdapter $cache, bool $enabled = true, bool $maintenance = false, ?\Throwable $exception = null): ScheduledTasksBrowserFallbackSubscriber
    {
        $runner = $this->createStub(ScheduledTaskRunner::class);
        $runner->method('runDueTasks')->willReturnCallback(function () use ($exception): int {
            ++$this->runs;
            if ($exception !== null) {
                throw $exception;
            }
            return 0;
        });
        $updateExecutor = $this->createStub(UpdateExecutor::class);
        $updateExecutor->method('isMaintenanceMode')->willReturn($maintenance);

        return new ScheduledTasksBrowserFallbackSubscriber($enabled, $cache, static fn (): ScheduledTaskRunner => $runner, $updateExecutor, new NullLogger());
    }
}
