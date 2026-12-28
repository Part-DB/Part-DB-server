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
     * @param  list<array{label: string, changes: list<array{field: string, before: string, after: string, hash: string, conflict: bool}>}>  $changed The
     *      hash is only set for texts, which can be shortened in the displayed values
     * @param  string[]  $undeleted The labels of the elements that would be restored
     * @param  string[]  $removed The labels of the elements that would be deleted
     * @param  list<array{label: string, reason: string, fields: string[]}>  $skipped The elements that would not be
     *      (completely) undone. The reason is a translation key, and the fields are the affected ones (empty for all).
     * @param  array{errors: list<array{label: string, field: string, message: string}>, warnings: list<array{label: string, field: string, message: string}>}  $violations The
     *      rules that the elements would violate afterward. The operation is not allowed, if there are errors.
     */
    public function __construct(
        public array $changed = [],
        public array $undeleted = [],
        public array $removed = [],
        public bool $incomplete = false,
        public bool $stockKept = false,
        public bool $elementsSkipped = false,
        public bool $filesKept = false,
        public array $skipped = [],
        public array $violations = ['errors' => [], 'warnings' => []],
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->violations['errors'] !== [];
    }

    public function isEmpty(): bool
    {
        return $this->changed === [] && $this->undeleted === [] && $this->removed === [];
    }

    /**
     * Returns a hash of the shown changes, to check if they are still the same when the user confirms them.
     */
    public function getHash(): string
    {
        return hash('sha256', json_encode(get_object_vars($this), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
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
