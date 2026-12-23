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


namespace App\Helpers;

/**
 * Helper functions to work with GTINs (Global Trade Item Numbers), which includes EAN, UPC and ISBN-13 codes.
 * Only the format and the check digit are validated, not whether the GS1 prefix is assigned.
 */
final class GTIN
{
    /** @var int[] The number of digits a GTIN can have */
    private const LENGTHS = [8, 12, 13, 14];

    /**
     * Returns the type of the given GTIN based on its format (e.g. "GTIN-13"), or null if it does not have the format
     * of a GTIN. The check digit is not verified.
     */
    public static function getType(string $gtin): ?string
    {
        if (!ctype_digit($gtin) || !in_array(strlen($gtin), self::LENGTHS, true)) {
            return null;
        }

        return 'GTIN-'.strlen($gtin);
    }

    /**
     * Checks if the given string is a GTIN with a correct check digit.
     */
    public static function isValid(string $gtin): bool
    {
        if (self::getType($gtin) === null) {
            return false;
        }

        //Counted from the right, the check digit has weight 1, and the digits before it alternate between 3 and 1.
        //The weighted sum including the check digit must be a multiple of 10
        $sum = 0;
        foreach (str_split(strrev($gtin)) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 1 : 3);
        }

        return $sum % 10 === 0;
    }
}
