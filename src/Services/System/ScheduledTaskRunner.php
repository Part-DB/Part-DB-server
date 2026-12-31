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

namespace App\Services\System;

use App\Scheduler\AsConfigurableTask;
use App\Services\LogSystem\RequestContextHelper;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Executes the due tasks of the default schedule within the current process, without a messenger consumer.
 * The state and the lock of the schedule are shared with the consumer, so no task is executed twice.
 * Heavy tasks are part of a different schedule, and therefore never executed here.
 */
class ScheduledTaskRunner
{
    public const string SCHEDULE_NAME = AsConfigurableTask::SCHEDULE_DEFAULT;
    public const string TRANSPORT_NAME = 'scheduler_'.self::SCHEDULE_NAME;

    public function __construct(
        #[Autowire(service: 'scheduler.provider.'.self::SCHEDULE_NAME)] private readonly ScheduleProviderInterface $scheduleProvider,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly ManagerRegistry $managerRegistry,
        #[Autowire(service: 'security.untracked_token_storage')] private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestContextHelper $requestContextHelper,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Executes all due tasks. Does nothing if another process is executing tasks currently.
     * As the entity manager is cleared and the user is logged out for the rest of the process, this must only be called
     * after the request was handled.
     * @return int The number of executed tasks (including failed ones)
     */
    public function runDueTasks(): int
    {
        $count = 0;
        //The generator remembers the state of the schedule, so a new one is needed each time to see the runs of other processes
        $generator = new MessageGenerator($this->scheduleProvider, self::SCHEDULE_NAME, $this->clock);

        try {
            foreach ($generator->getMessages() as $context => $message) {
                $this->isolateFromRequest();

                //The scheduler only dispatches its events within a messenger consumer, so this has to be done here
                $preRunEvent = new PreRunEvent($this->scheduleProvider, $context, $message);
                $this->eventDispatcher->dispatch($preRunEvent);
                if ($preRunEvent->shouldCancel()) {
                    continue;
                }

                ++$count;

                try {
                    //The ReceivedStamp ensures that the message is handled directly and not sent to a transport
                    $envelope = $this->messageBus->dispatch(Envelope::wrap($message, [
                        new ScheduledStamp($context),
                        new ReceivedStamp(self::TRANSPORT_NAME),
                    ]));
                } catch (\Throwable $exception) {
                    $this->logger->error('Scheduled task failed: {message}', [
                        'message' => $exception->getMessage(),
                        'exception' => $exception,
                    ]);
                    $this->eventDispatcher->dispatch(new FailureEvent($this->scheduleProvider, $context, $message, $exception));
                    continue;
                }

                $this->eventDispatcher->dispatch(new PostRunEvent($this->scheduleProvider, $context, $message,
                    $envelope->last(HandledStamp::class)?->getResult()));
            }
        } finally {
            //In worker mode the lock object outlives the request and would block all other processes
            $generator->getSchedule()->getLock()?->release();
        }

        return $count;
    }

    /**
     * Ensures that the task is not affected by the request that was handled before in this process.
     */
    private function isolateFromRequest(): void
    {
        //Entities changed by the request, but not saved (e.g. because the form was invalid), must not be saved by the task
        $manager = $this->managerRegistry->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->managerRegistry->resetManager();
        } else {
            $manager->clear();
        }

        //Changes must neither be attributed to the user who made the request, nor be undone together with their changes
        $this->tokenStorage->setToken(null);
        $this->requestContextHelper->reset();
    }
}
