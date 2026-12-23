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

namespace App\Services\Misc;

use InvalidArgumentException;

/**
 * This Parser allows to parse number ranges like 1-3, 4, 5.
 * @see \App\Tests\Services\Misc\RangeParserTest
 */
class RangeParser
{
    /**
     * The default maximum amount of numbers a range string can expand to, to prevent memory exhaustion by huge ranges.
     */
    public const MAX_NUMBERS = 2000;

    /**
     * Converts the given range string to an array of all numbers in the given range.
     *
     * @param string $range_str A range string like '1-3, 5, 6'
     * @param int $max_numbers The maximum amount of numbers the range string is allowed to expand to
     *
     * @return int[] An array with all numbers from the range (e.g. [1, 2, 3, 5, 6]
     * @throws InvalidArgumentException If the range string is invalid or contains more than $max_numbers numbers
     */
    public function parse(string $range_str, int $max_numbers = self::MAX_NUMBERS): array
    {
        //Normalize number separator (we allow , and ;):
        $range_str = str_replace(';', ',', $range_str);

        $numbers = explode(',', $range_str);
        $ranges = [];
        $count = 0;
        foreach ($numbers as $number) {
            $number = trim($number);
            //Extract min / max if token is a range
            $matches = [];
            if (preg_match('/^(-?\s*\d+)\s*-\s*(-?\s*\d+)$/', $number, $matches)) {
                //Check the size before generating the range, as generating it could already exhaust the memory
                $count += abs((int) $matches[2] - (int) $matches[1]) + 1;
                $this->assertNotTooLarge($count, $max_numbers);
                $ranges[] = $this->generateMinMaxRange($matches[1], $matches[2]);
            } elseif (is_numeric($number)) {
                $this->assertNotTooLarge(++$count, $max_numbers);
                $ranges[] = [(int) $number];
            } elseif ($number === '') { //Allow empty tokens
                continue;
            } else {
                throw new InvalidArgumentException('Invalid range encoutered: '.$number);
            }
        }

        //Flatten ranges array
        return array_merge([], ...$ranges);
    }

    /**
     * Checks if the given string is a valid range.
     *
     * @param string $range_str The string that should be checked
     * @param int $max_numbers The maximum amount of numbers the range string is allowed to expand to
     *
     * @return bool true if the string is valid, false if not
     */
    public function isValidRange(string $range_str, int $max_numbers = self::MAX_NUMBERS): bool
    {
        try {
            $this->parse($range_str, $max_numbers);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function assertNotTooLarge(int|float $count, int $max_numbers): void
    {
        if ($count > $max_numbers) {
            throw new InvalidArgumentException(sprintf('The range contains more than %d numbers.', $max_numbers));
        }
    }

    protected function generateMinMaxRange(string $min_, string $max_): array
    {
        $min = (int) $min_;
        $max = (int) $max_;

        //Ensure that $max > $min
        if ($min > $max) {
            $a = $max;
            $max = $min;
            $min = $a;
        }

        $tmp = [];
        while ($min <= $max) {
            $tmp[] = $min;
            ++$min;
        }

        return $tmp;
    }
}
