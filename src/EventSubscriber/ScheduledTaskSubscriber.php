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

namespace App\EventSubscriber;

use App\Scheduler\AsConfigurableTask;
use App\Services\System\ScheduledTaskTracker;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

/**
 * Cancels the runs of tasks with the {@see AsConfigurableTask} attribute which are not due yet according to the settings,
 * and saves the result of the others.
 */
final class ScheduledTaskSubscriber implements EventSubscriberInterface
{
    /** @var array<string, array{\DateTimeImmutable, int}> The start time and timer of the running tasks */
    private array $running = [];

    public function __construct(
        private readonly ScheduledTaskTracker $tracker,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PreRunEvent::class => 'onPreRun',
            PostRunEvent::class => 'onPostRun',
            FailureEvent::class => 'onFailure',
        ];
    }

    public function onPreRun(PreRunEvent $event): void
    {
        $task = $this->getTask($event->getMessage());
        if ($task === null) {
            return;
        }

        try {
            $due = $this->tracker->isDue($task);
        } catch (\Throwable $exception) {
            //E.g. the database is not reachable. This must not stop the messenger consumer
            $this->logException('Could not check if the scheduled task {task} is due: {message}', $task, $exception);
            $due = false;
        }

        if (!$due) {
            $event->shouldCancel(true);
            return;
        }

        $this->running[$task->key] = [$this->clock->now(), hrtime(true)];
    }

    public function onPostRun(PostRunEvent $event): void
    {
        $this->saveRun($event->getMessage(), null);
    }

    public function onFailure(FailureEvent $event): void
    {
        $error = $event->getError();
        //Messenger wraps the exceptions of the tasks
        if ($error instanceof HandlerFailedException) {
            $error = $error->getPrevious() ?? $error;
        }

        $this->saveRun($event->getMessage(), $error->getMessage() !== '' ? $error->getMessage() : $error::class);
    }

    private function saveRun(object $message, ?string $error): void
    {
        $task = $this->getTask($message);
        if ($task === null || !isset($this->running[$task->key])) {
            return;
        }

        [$start, $timer] = $this->running[$task->key];
        unset($this->running[$task->key]);

        try {
            $this->tracker->saveRun($task->key, $start, intdiv(hrtime(true) - $timer, 1_000_000), $error);
        } catch (\Throwable $exception) {
            $this->logException('Could not save the result of the scheduled task {task}: {message}', $task, $exception);
        }
    }

    private function getTask(object $message): ?AsConfigurableTask
    {
        //The services of the tasks are named like their class
        if (!$message instanceof ServiceCallMessage || !class_exists($message->getServiceId())) {
            return null;
        }

        $attributes = (new \ReflectionClass($message->getServiceId()))->getAttributes(AsConfigurableTask::class);

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    private function logException(string $message, AsConfigurableTask $task, \Throwable $exception): void
    {
        $this->logger->error($message, [
            'task' => $task->key,
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }
}
