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

use App\Services\System\ScheduledTaskRunner;
use App\Services\System\UpdateExecutor;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/**
 * Executes due scheduled tasks after the response was sent to the browser, for installations without a messenger consumer.
 * If a consumer (permanently running or started by a cronjob) was active during the last day, this does nothing.
 */
final class ScheduledTasksBrowserFallbackSubscriber implements EventSubscriberInterface
{
    private const string CACHE_KEY_CHECKED = 'partdb_browser_fallback_checked';
    private const string CACHE_KEY_CONSUMER = 'partdb_consumer_active';

    /** @var int Requests check at most once in this time (in seconds) for due tasks */
    private const int CHECK_INTERVAL = 60;
    /** @var int How long (in seconds) a consumer is considered as active. A bit more than a day, to support daily cronjobs */
    private const int CONSUMER_TTL = 25 * 60 * 60;
    /** @var int A running consumer reports at most once in this time (in seconds) that it is active */
    private const int CONSUMER_REPORT_INTERVAL = 5 * 60;

    private ?int $lastConsumerReport = null;

    /**
     * @param  \Closure(): ScheduledTaskRunner  $taskRunner
     */
    public function __construct(
        #[Autowire(env: 'bool:SCHEDULER_BROWSER_FALLBACK')] private readonly bool $enabled,
        #[Autowire(service: 'cache.scheduler')] private readonly CacheItemPoolInterface $cache,
        #[AutowireServiceClosure(ScheduledTaskRunner::class)] private readonly \Closure $taskRunner,
        private readonly UpdateExecutor $updateExecutor,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            //After all other listeners, as the runner changes the state of the application (e.g. logs out the user)
            KernelEvents::TERMINATE => ['onTerminate', -2048],
            WorkerStartedEvent::class => 'onWorkerActive',
            WorkerRunningEvent::class => 'onWorkerActive',
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        //The response was already sent, so an error can not be shown to the user anymore
        try {
            $checked = $this->cache->getItem(self::CACHE_KEY_CHECKED);
            if ($checked->isHit()) {
                return;
            }
            $this->cache->save($checked->set(true)->expiresAfter(self::CHECK_INTERVAL));

            if ($this->cache->hasItem(self::CACHE_KEY_CONSUMER) || $this->updateExecutor->isMaintenanceMode()) {
                return;
            }

            //A visitor leaving the page must not abort the task
            $previous = ignore_user_abort(true);
            try {
                ($this->taskRunner)()->runDueTasks();
            } finally {
                ignore_user_abort((bool) $previous);
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Could not execute the scheduled tasks: {message}', [
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);
        }
    }

    public function onWorkerActive(WorkerStartedEvent|WorkerRunningEvent $event): void
    {
        if (!in_array(ScheduledTaskRunner::TRANSPORT_NAME, $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            return;
        }

        if ($this->lastConsumerReport !== null && time() - $this->lastConsumerReport < self::CONSUMER_REPORT_INTERVAL) {
            return;
        }

        $this->lastConsumerReport = time();
        $this->cache->save($this->cache->getItem(self::CACHE_KEY_CONSUMER)->set(true)->expiresAfter(self::CONSUMER_TTL));
    }
}
