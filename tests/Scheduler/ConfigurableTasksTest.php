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

namespace App\Tests\Scheduler;

use App\Scheduler\AsConfigurableTask;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use PHPUnit\Framework\TestCase;

/**
 * Checks the attributes of all tasks, as mistakes in them would only be noticed when the task should be executed.
 */
final class ConfigurableTasksTest extends TestCase
{
    public function testAttributesAreValid(): void
    {
        $keys = [];
        foreach (glob(__DIR__.'/../../src/Scheduler/*.php') as $file) {
            /** @var class-string $class */
            $class = 'App\\Scheduler\\'.basename($file, '.php');
            foreach ((new \ReflectionClass($class))->getAttributes(AsConfigurableTask::class) as $attribute) {
                $task = $attribute->newInstance();
                self::assertTrue(method_exists($class, '__invoke'), $class);
                self::assertLessThanOrEqual(64, strlen($task->key), $class);
                self::assertNotContains($task->key, $keys, $class);
                self::assertTrue(property_exists($task->settings, $task->property), $class);
                self::assertSame(ScheduledTaskInterval::class, (string) (new \ReflectionProperty($task->settings, $task->property))->getType(), $class);
                $keys[] = $task->key;
            }
        }

        self::assertContains('update_exchange_rates', $keys);
    }

    public function testHeavyTasksAreNotInTheScheduleOfTheBrowserFallback(): void
    {
        self::assertSame('default', (new AsConfigurableTask('test', \stdClass::class, 'test'))->schedule);
        self::assertSame('heavy', (new AsConfigurableTask('test', \stdClass::class, 'test', heavy: true))->schedule);
    }
}
