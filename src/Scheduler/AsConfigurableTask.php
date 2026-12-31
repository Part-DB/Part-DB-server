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

namespace App\Scheduler;

use App\Settings\SystemSettings\ScheduledTaskInterval;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Executes the __invoke() method of the class regularly, in an interval chosen by the user in the settings.
 *
 * The schedule is built while compiling the container, so it can not depend on the settings. Therefore, the task is
 * triggered every hour, and the {@see \App\EventSubscriber\ScheduledTaskSubscriber} cancels the run if it is not due yet.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsConfigurableTask extends AsPeriodicTask
{
    public const string SCHEDULE_DEFAULT = 'default';
    /** The tasks of this schedule are only executed by a messenger consumer, never after browser requests */
    public const string SCHEDULE_HEAVY = 'heavy';

    /**
     * @param  string  $key The unique key under which the last run is saved (max. 64 characters). Must not be changed later
     * @param  class-string  $settings The settings class containing the interval
     * @param  string  $property The property of the settings class, whose type must be {@see ScheduledTaskInterval}
     * @param  bool  $heavy True, if the task can take longer than a few seconds, or needs a lot of memory. Such a task is
     *                      not executed by the browser fallback, but requires a messenger consumer or cronjob.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $settings,
        public readonly string $property,
        public readonly bool $heavy = false,
    ) {
        parent::__construct(frequency: '1 hour', schedule: $heavy ? self::SCHEDULE_HEAVY : self::SCHEDULE_DEFAULT);
    }
}
