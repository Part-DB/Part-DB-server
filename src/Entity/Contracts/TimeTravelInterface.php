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

namespace App\Entity\Contracts;

interface TimeTravelInterface
{
    /**
     * Checks if this entry has information which data has changed.
     *
     * @return bool true if this entry has information about the changed data
     */
    public function hasOldDataInformation(): bool;

    /**
     * Checks if the old data was logged completely. Part-DB versions before 3.0 cut off long texts, which is not
     * noted in the entry, so this is only true for entries that were marked by markOldDataComplete().
     */
    public function isOldDataComplete(): bool;

    /**
     * Notes that the old data of this entry was logged completely, so texts ending with "..." are no shortened ones.
     * @return $this
     */
    public function markOldDataComplete(): static;

    /**
     * Returns the data the entity had before this log entry.
     */
    public function getOldData(): array;

    /**
     * Returns the timestamp associated with this change.
     */
    public function getTimestamp(): \DateTimeInterface;
}
