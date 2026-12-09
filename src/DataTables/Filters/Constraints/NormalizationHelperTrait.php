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

namespace App\DataTables\Filters\Constraints;

/**
 * Helpers to read and validate the normalized data of a constraint (see SerializableConstraintInterface).
 * All of them throw an \InvalidArgumentException, if the data does not have the expected form.
 */
trait NormalizationHelperTrait
{
    /**
     * @param  array<string, mixed>  $data
     * @param  string[]  $allowed
     */
    protected static function readNormalizedOperator(array $data, array $allowed): string
    {
        $operator = $data['operator'] ?? null;
        if (!is_string($operator) || !in_array($operator, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid operator in the normalized constraint!');
        }

        return $operator;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function readNormalizedString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException(sprintf('The value "%s" of the normalized constraint must be a string!', $key));
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function readNormalizedNumber(array $data, string $key): int|float|null
    {
        $value = $data[$key] ?? null;
        if ($value !== null && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException(sprintf('The value "%s" of the normalized constraint must be a number!', $key));
        }

        return $value;
    }
}
