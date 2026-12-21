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

namespace App\Services\InfoProviderSystem;

/**
 * Converts the lead times the info providers report (like "84 Days", "16" weeks or "Factory Lead Time: 30 Weeks")
 * into a number of days. Providers answer in the language of the API account, so the German units (like "182 Tage" of
 * Mouser) are understood as well.
 * @see \App\Tests\Services\InfoProviderSystem\LeadTimeParserTest
 */
final class LeadTimeParser
{
    /**
     * Longer lead times are placeholders rather than statements (some distributors report "999 Weeks"), so they are
     * treated as unknown. This is about five years.
     */
    public const MAX_PLAUSIBLE_DAYS = 1830;

    private const UNIT_PATTERN = '(days?|d|weeks?|wks?|w|months?|tag(?:en?)?|wochen?|monat(?:en?)?)';

    /**
     * Parses a lead time given as text with a unit, like "84 Days", "12 weeks" or "3 Months". The first number with a
     * unit is used, so a prefix like "Factory Lead Time:" does not matter.
     * @param  string|null  $text The lead time as text
     * @param  string|null  $default_unit The unit of a plain number without a unit ("days", "weeks" or "months"), or
     * null if a plain number must not be accepted
     * @return int|null The lead time in days (rounded up), or null if the text contains no plausible lead time
     */
    public static function parseToDays(?string $text, ?string $default_unit = null): ?int
    {
        if ($text === null) {
            return null;
        }
        $text = trim($text);

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*'.self::UNIT_PATTERN.'\b/i', $text, $matches) === 1) {
            return self::toDays((float) str_replace(',', '.', $matches[1]), $matches[2]);
        }

        if ($default_unit !== null && is_numeric($text)) {
            return self::toDays((float) $text, $default_unit);
        }

        return null;
    }

    /**
     * Converts an amount in the given unit ("days", "weeks" or "months", or a German unit like "Tage") into days.
     * @return int|null The lead time in days (rounded up), or null if it is not plausible
     */
    public static function toDays(float $amount, string $unit): ?int
    {
        $unit = strtolower($unit);
        $days = match (true) {
            str_starts_with($unit, 'd'), str_starts_with($unit, 't') => $amount,
            str_starts_with($unit, 'w') => $amount * 7,
            str_starts_with($unit, 'm') => $amount * 365 / 12,
            default => throw new \InvalidArgumentException('Unknown lead time unit: '.$unit),
        };

        //Round to avoid floating point noise (like 7.000000001 days), before rounding up to whole days
        $days = (int) ceil(round($days, 6));

        return $days > 0 && $days <= self::MAX_PLAUSIBLE_DAYS ? $days : null;
    }
}
