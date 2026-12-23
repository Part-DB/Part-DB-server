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

    public const KIND_BOOK = 'book';
    public const KIND_SHEET_MUSIC = 'sheet_music';
    public const KIND_PERIODICAL = 'periodical';
    public const KIND_INTERNAL = 'internal';

    public const PACKAGING_OUTER_PACK = 'outer_pack';
    public const PACKAGING_VARIABLE_MEASURE = 'variable_measure';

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

        return self::calculateCheckDigit(substr($gtin, 0, -1)) === substr($gtin, -1);
    }

    /**
     * Returns all notations of the given GTIN, which identify the same item and only differ in the number of leading
     * zeros (e.g. a 12-digit UPC and the same code as 13-digit EAN). The given GTIN itself is always included.
     * @return string[]
     */
    public static function getEquivalentForms(string $gtin): array
    {
        if (!self::isValid($gtin)) {
            return [$gtin];
        }

        $padded = str_pad($gtin, 14, '0', STR_PAD_LEFT);
        $forms = [];
        foreach (self::LENGTHS as $length) {
            //Digits can only be left out, if they are all zeros
            if ((int) substr($padded, 0, 14 - $length) === 0) {
                $forms[] = substr($padded, 14 - $length);
            }
        }

        return $forms;
    }

    /**
     * Returns the special kind of the given GTIN (one of the KIND_* constants), based on its GS1 prefix.
     * Returns null for normal trade items and invalid GTINs.
     */
    public static function getKind(string $gtin): ?string
    {
        if (!self::isValid($gtin)) {
            return null;
        }

        //GTIN-8 codes have their own prefix ranges
        $gtin8 = self::getEquivalentForms($gtin)[0];
        if (strlen($gtin8) === 8) {
            return in_array($gtin8[0], ['0', '2'], true) ? self::KIND_INTERNAL : null;
        }

        //The prefix starts after the indicator digit of the 14-digit form
        $item = substr(str_pad($gtin, 14, '0', STR_PAD_LEFT), 1);

        return match (true) {
            str_starts_with($item, '9790') => self::KIND_SHEET_MUSIC,
            in_array(substr($item, 0, 3), ['978', '979'], true) => self::KIND_BOOK,
            str_starts_with($item, '977') => self::KIND_PERIODICAL,
            $item[0] === '2', in_array(substr($item, 0, 2), ['02', '04'], true) => self::KIND_INTERNAL,
            default => null,
        };
    }

    /**
     * Returns the packaging level (one of the PACKAGING_* constants) encoded in the indicator digit of a GTIN-14.
     * Returns null if the GTIN does not contain a packaging level.
     */
    public static function getPackaging(string $gtin): ?string
    {
        if (strlen($gtin) !== 14 || !self::isValid($gtin)) {
            return null;
        }

        return match ($gtin[0]) {
            '0' => null,
            '9' => self::PACKAGING_VARIABLE_MEASURE,
            default => self::PACKAGING_OUTER_PACK,
        };
    }

    /**
     * Returns the GTIN-13 of the item contained in the outer pack identified by the given GTIN-14.
     * Returns null if the GTIN does not identify an outer pack.
     */
    public static function getContainedGTIN(string $gtin): ?string
    {
        if (self::getPackaging($gtin) !== self::PACKAGING_OUTER_PACK) {
            return null;
        }

        $reference = substr($gtin, 1, 12);

        return $reference.self::calculateCheckDigit($reference);
    }

    /**
     * Calculates the check digit for the given digits (without check digit).
     */
    private static function calculateCheckDigit(string $digits): string
    {
        //Counted from the right, the digits are weighted alternating with 3 and 1
        $sum = 0;
        foreach (str_split(strrev($digits)) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 3 : 1);
        }

        return (string) ((10 - $sum % 10) % 10);
    }
}
