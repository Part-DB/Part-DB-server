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

use Brick\Math\BigDecimal;
use Symfony\Component\Intl\Currencies;

/**
 * Parses prices, which are formatted for humans (like "1,234.56 $" or "€ 2,10").
 * @see \App\Tests\Services\InfoProviderSystem\PriceParserTest
 */
final class PriceParser
{
    private function __construct()
    {
    }

    /**
     * Returns the first number in the given text as decimal string (with a dot as decimal separator), or null if there is none.
     * @param  string|null  $currency The ISO code of the currency. A single separator followed by three digits (like
     * "1,234") is a thousands separator for currencies without decimals (like JPY).
     * @param  bool  $commaGroupsThousands Whether "1,234" means 1234 (true) or 1.234 (false) for all other currencies
     */
    public static function parse(?string $price, ?string $currency = null, bool $commaGroupsThousands = false): ?string
    {
        if ($price === null) {
            return null;
        }

        //Machine-readable numbers (like "1e-5" or ".55", as used by schema.org or OpenGraph) are complete, so they must not be cut at the first non-digit
        if (preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/D', trim($price)) === 1) {
            return (string) BigDecimal::of(trim($price));
        }

        if (!preg_match('/\d(?:[\d.,]|[\s\x{A0}\x{202F}\'’](?=\d{3}))*/u', $price, $matches)) {
            return null;
        }

        //Whitespace and apostrophes are only used to group the digits
        $number = rtrim(preg_replace('/[^\d.,]/u', '', $matches[0]), '.,');

        $lastDot = strrpos($number, '.');
        $lastComma = strrpos($number, ',');

        if ($lastDot !== false && $lastComma !== false) {
            //If both are used, the last one is the decimal separator
            $decimalSeparator = $lastDot > $lastComma ? '.' : ',';
        } else {
            $separator = $lastDot !== false ? '.' : ',';
            $isGrouped = substr_count($number, $separator) > 1
                || (preg_match('/^[1-9]\d{0,2}[.,]\d{3}$/', $number) === 1
                    && (self::hasNoDecimals($currency) || ($separator === ',' && $commaGroupsThousands)));
            $decimalSeparator = $isGrouped ? null : $separator;
        }

        if ($decimalSeparator === null) {
            return str_replace(['.', ','], '', $number);
        }

        $number = str_replace($decimalSeparator === '.' ? ',' : '.', '', $number);

        return str_replace(',', '.', $number);
    }

    private static function hasNoDecimals(?string $currency): bool
    {
        return $currency !== null && Currencies::exists($currency) && Currencies::getFractionDigits($currency) === 0;
    }
}
