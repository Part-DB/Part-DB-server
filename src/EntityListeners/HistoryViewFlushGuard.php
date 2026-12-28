<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\EntityListeners;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Prevents that the old state of an element is saved, if it is only displayed: The history view changes the loaded
 * entities, so any flush afterward would write them (and everything removed from their collections) to the database.
 *
 * The protection ends when the entity manager is cleared, as the changed entities are not known to it anymore then.
 * @see \App\Tests\EntityListeners\HistoryViewFlushGuardTest
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 1000)]
#[AsDoctrineListener(event: Events::onClear)]
final class HistoryViewFlushGuard implements ResetInterface
{
    private bool $active = false;

    /**
     * Forbids to save anything, until the entity manager is cleared.
     */
    public function activate(): void
    {
        $this->active = true;
    }

    public function onFlush(): void
    {
        if ($this->active) {
            throw new \LogicException('Nothing can be saved after an element was reverted for display, as this would save its old state too. Clear the entity manager before.');
        }
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->active = false;
    }
}
