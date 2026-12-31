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

use App\Entity\System\ScheduledTaskState;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use App\Settings\SystemSettings\ScheduledTasksSettings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Jbtronics\SettingsBundle\Manager\SettingsHydratorInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Executes scheduled tasks in the interval chosen in the settings, and remembers the result of the last run.
 *
 * The schedule itself only triggers the tasks every hour. It must not depend on the settings, as a running messenger
 * consumer builds it only once.
 */
final readonly class ScheduledTaskTracker
{
    /** @var int Tasks are executed up to this time (in seconds) too early, as the triggers are not perfectly regular */
    private const int TOLERANCE = 30 * 60;
    /** @var int Failed tasks are repeated after this time (in seconds), even if the interval is longer */
    private const int RETRY_INTERVAL = 24 * 60 * 60;

    public function __construct(
        private ManagerRegistry $managerRegistry,
        private ScheduledTasksSettings $settings,
        private SettingsHydratorInterface $settingsHydrator,
        private MetadataManagerInterface $settingsMetadata,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Executes the task, if its last run is long enough ago. Exceptions of the task are logged and saved, but not thrown.
     * @param  string  $name The unique name of the task, under which its state is saved
     * @param  \Closure(ScheduledTasksSettings): ScheduledTaskInterval  $interval Selects the interval of the task from the settings
     * @param  \Closure(): void  $task
     * @return bool True if the task was executed (even if it failed)
     */
    public function runIfDue(string $name, \Closure $interval, \Closure $task): bool
    {
        if (!$this->isDue($name, $interval($this->loadSettings()))) {
            return false;
        }

        $start = $this->clock->now();
        $timer = hrtime(true);
        $error = null;

        try {
            $task();
        } catch (\Throwable $exception) {
            $error = $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class;
            $this->logger->error('Scheduled task {task} failed: {message}', [
                'task' => $name,
                'message' => $error,
                'exception' => $exception,
            ]);
        }

        $this->saveState($name, $start, intdiv(hrtime(true) - $timer, 1_000_000), $error);

        return true;
    }

    public function getState(string $name): ?ScheduledTaskState
    {
        return $this->managerRegistry->getManager()->find(ScheduledTaskState::class, $name);
    }

    /**
     * The settings cache keeps its values in memory, so a running messenger consumer would not notice changed intervals.
     */
    private function loadSettings(): ScheduledTasksSettings
    {
        return $this->settingsHydrator->hydrate($this->settings,
            $this->settingsMetadata->getSettingsMetadata(ScheduledTasksSettings::class), ignoreCache: true);
    }

    private function isDue(string $name, ScheduledTaskInterval $interval): bool
    {
        $seconds = $interval->getSeconds();
        if ($seconds === null) {
            return false;
        }

        $state = $this->getState($name);
        if ($state === null) {
            return true;
        }

        if (!$state->isSuccessful()) {
            $seconds = min($seconds, self::RETRY_INTERVAL);
        }

        $elapsed = $this->clock->now()->getTimestamp() - $state->getLastRun()->getTimestamp();

        //A run in the future means that the clock was wrong back then, so it must not block the task
        return $elapsed < 0 || $elapsed >= $seconds - self::TOLERANCE;
    }

    private function saveState(string $name, \DateTimeImmutable $start, int $duration, ?string $error): void
    {
        $manager = $this->managerRegistry->getManager();
        if ($error !== null) {
            //Do not save the unfinished changes of a failed task. A failed flush also closes the entity manager
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $manager = $this->managerRegistry->resetManager();
            } else {
                $manager->clear();
            }
        }

        $state = $manager->find(ScheduledTaskState::class, $name);
        if ($state === null) {
            $manager->persist(new ScheduledTaskState($name, $start, $duration, $error));
        } else {
            $state->update($start, $duration, $error);
        }
        $manager->flush();
    }
}
