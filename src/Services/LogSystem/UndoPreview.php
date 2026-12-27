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

namespace App\Services\LogSystem;

/**
 * Describes what undoing or reverting a log entry would change. All labels and values are formatted as HTML.
 */
final readonly class UndoPreview
{
    /**
     * @param  list<array{label: string, changes: list<array{field: string, before: string, after: string, conflict: bool}>}>  $changed
     * @param  string[]  $undeleted The labels of the elements that would be restored
     * @param  string[]  $removed The labels of the elements that would be deleted
     */
    public function __construct(
        public array $changed = [],
        public array $undeleted = [],
        public array $removed = [],
        public bool $incomplete = false,
        public bool $stockKept = false,
        public bool $elementsSkipped = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->changed === [] && $this->undeleted === [] && $this->removed === [];
    }

    /**
     * Whether a field would be overwritten, that was changed again after the change that should be undone.
     */
    public function hasConflicts(): bool
    {
        return array_any($this->changed, static fn(array $element): bool => array_any($element['changes'],
            static fn(array $change): bool => $change['conflict']));
    }
}
