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

namespace App\Entity\System;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Remembers when a scheduled task was executed the last time, and whether it was successful.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scheduled_task_states')]
class ScheduledTaskState
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $name;

    /** The start time of the last run */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastRun;

    /** The duration of the last run in milliseconds */
    #[ORM\Column(type: Types::INTEGER)]
    private int $duration;

    /** The error of the last run, null if it was successful */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error;

    public function __construct(string $name, \DateTimeImmutable $lastRun, int $duration, ?string $error)
    {
        $this->name = $name;
        $this->update($lastRun, $duration, $error);
    }

    public function update(\DateTimeImmutable $lastRun, int $duration, ?string $error): void
    {
        $this->lastRun = $lastRun;
        $this->duration = $duration;
        $this->error = $error;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLastRun(): \DateTimeImmutable
    {
        return $this->lastRun;
    }

    public function getDuration(): int
    {
        return $this->duration;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}
