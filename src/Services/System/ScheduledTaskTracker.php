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
use App\Scheduler\AsConfigurableTask;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Jbtronics\SettingsBundle\Manager\SettingsHydratorInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Decides if a scheduled task is due according to the interval chosen in the settings, and remembers the result of its last run.
 */
final readonly class ScheduledTaskTracker
{
    /** @var int Tasks are executed up to this time (in seconds) too early, as the triggers are not perfectly regular */
    private const int TOLERANCE = 30 * 60;
    /** @var int Failed tasks are repeated after this time (in seconds), even if the interval is longer */
    private const int RETRY_INTERVAL = 24 * 60 * 60;

    public function __construct(
        private ManagerRegistry $managerRegistry,
        private SettingsManagerInterface $settingsManager,
        private SettingsHydratorInterface $settingsHydrator,
        private MetadataManagerInterface $settingsMetadata,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether the task has to be executed now, according to the interval in the settings and its last run.
     */
    public function isDue(AsConfigurableTask $task): bool
    {
        $seconds = $this->getInterval($task)->getSeconds();
        if ($seconds === null) {
            return false;
        }

        $state = $this->getState($task->key);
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

    public function getState(string $key): ?ScheduledTaskState
    {
        return $this->managerRegistry->getManager()->find(ScheduledTaskState::class, $key);
    }

    /**
     * The settings cache keeps its values in memory, so a running messenger consumer would not notice changed intervals.
     */
    private function getInterval(AsConfigurableTask $task): ScheduledTaskInterval
    {
        $settings = $this->settingsHydrator->hydrate($this->settingsManager->get($task->settings),
            $this->settingsMetadata->getSettingsMetadata($task->settings), ignoreCache: true);
        $interval = (new \ReflectionProperty($settings, $task->property))->getValue($settings);

        if (!$interval instanceof ScheduledTaskInterval) {
            throw new \LogicException(sprintf('The property %s::$%s must be a %s.', $task->settings, $task->property, ScheduledTaskInterval::class));
        }

        return $interval;
    }

    /**
     * Saves the result of a run.
     * @param  string  $key The key of the task
     * @param  int  $duration The duration in milliseconds
     * @param  string|null  $error Null, if the run was successful
     */
    public function saveRun(string $key, \DateTimeImmutable $start, int $duration, ?string $error): void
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

        $state = $manager->find(ScheduledTaskState::class, $key);
        if ($state === null) {
            $manager->persist(new ScheduledTaskState($key, $start, $duration, $error));
        } else {
            $state->update($start, $duration, $error);
        }
        $manager->flush();
    }
}
