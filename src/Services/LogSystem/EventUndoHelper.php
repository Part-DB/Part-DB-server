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

/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace App\Services\LogSystem;

use App\Entity\Contracts\LogWithEventUndoInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use Symfony\Contracts\Service\ResetInterface;

class EventUndoHelper implements ResetInterface
{
    protected ?AbstractLogEntry $undone_event = null;

    /** @var array<string, array<class-string<AbstractLogEntry>, AbstractLogEntry>> The undone changes by their target and type */
    private array $undone_changes = [];

    protected EventUndoMode $mode = EventUndoMode::UNDO;

    public function __construct()
    {
    }

    public function setMode(EventUndoMode $mode): void
    {
        $this->mode = $mode;
    }

    public function getMode(): EventUndoMode
    {
        return $this->mode;
    }

    /**
     * Set which event log is currently undone.
     * After the flush this message is cleared.
     *
     * @param  iterable<AbstractLogEntry>  $all_undone If multiple changes are undone at once, all of them (newest first),
     *      so that every new log entry refers to the change it undoes. $undone_event is used, if there is none.
     */
    public function setUndoneEvent(?AbstractLogEntry $undone_event, iterable $all_undone = []): void
    {
        $this->undone_event = $undone_event;
        $this->undone_changes = [];
        foreach ($all_undone as $entry) {
            if ($entry instanceof ElementCreatedLogEntry || $entry instanceof ElementEditedLogEntry || $entry instanceof ElementDeletedLogEntry) {
                $this->undone_changes[$this->key($entry->getTargetType(), $entry->getTargetID())][$entry::class] ??= $entry;
            }
        }
    }

    /**
     * Lets the log entry refer to the event that is undone by the logged change, if something is currently undone.
     */
    public function applyTo(AbstractLogEntry&LogWithEventUndoInterface $log): void
    {
        if ($this->undone_event !== null) {
            $log->setUndoneEvent($this->findUndoneChange($log) ?? $this->undone_event, $this->mode);
        }
    }

    private function findUndoneChange(AbstractLogEntry $log): ?AbstractLogEntry
    {
        //An element is removed from a collection, because its creation is undone
        $key = $log instanceof CollectionElementDeleted ? $this->key($log->getDeletedElementType(), $log->getDeletedElementID())
            : $this->key($log->getTargetType(), $log->getTargetID());
        $changes = $this->undone_changes[$key] ?? [];
        $undone_type = match (true) {
            $log instanceof ElementCreatedLogEntry => ElementDeletedLogEntry::class,
            $log instanceof ElementDeletedLogEntry, $log instanceof CollectionElementDeleted => ElementCreatedLogEntry::class,
            default => ElementEditedLogEntry::class,
        };

        return $changes[$undone_type] ?? array_first($changes);
    }

    private function key(?LogTargetType $type, ?int $id): string
    {
        return $type?->value.':'.$id;
    }

    /**
     * Returns event that is currently undone.
     */
    public function getUndoneEvent(): ?AbstractLogEntry
    {
        return $this->undone_event;
    }

    /**
     * Clear the currently set undone event.
     */
    public function clearUndoneEvent(): void
    {
        $this->undone_event = null;
        $this->undone_changes = [];
    }

    /**
     * Check if an event is undone.
     */
    public function isUndo(): bool
    {
        return $this->undone_event instanceof AbstractLogEntry;
    }

    /**
     * Called automatically between two requests, so that nothing is carried over to the next request, if this one failed
     * before its changes were flushed.
     */
    public function reset(): void
    {
        $this->clearUndoneEvent();
        $this->mode = EventUndoMode::UNDO;
    }
}
