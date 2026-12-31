<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\Doctrine\Middleware;

use App\Doctrine\Functions\SiValueSort;
use App\Exceptions\InvalidRegexException;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Pdo\Sqlite;

/**
 * This middleware is used to add the regexp operator to the SQLite platform.
 * As a PHP callback is called for every entry to compare it is most likely much slower than using regex on MySQL.
 * But as regex is not often used, this should be fine for most use cases, also it is almost impossible to implement a better solution.
 */
class SQLiteRegexExtensionMiddlewareDriver extends AbstractDriverMiddleware
{
    public function connect(#[\SensitiveParameter] array $params): Connection
    {
        //Do connect process first
        $connection = parent::connect($params);

        //Then add the functions if we are on SQLite
        if ($params['driver'] === 'pdo_sqlite') {
            $native_connection = $connection->getNativeConnection();

            if ($native_connection instanceof Sqlite) {
                $native_connection->createFunction('REGEXP', self::regexp(...), 2, Sqlite::DETERMINISTIC);
                $native_connection->createFunction('FIELD', self::field(...), -1, Sqlite::DETERMINISTIC);
                $native_connection->createFunction('FIELD2', self::field2(...), 2, Sqlite::DETERMINISTIC);

                //Create a new collation for natural sorting
                $native_connection->createCollation('NATURAL_CMP', strnatcmp(...));

                //Create a function for SI prefix value sorting
                $native_connection->createFunction('SI_VALUE', SiValueSort::sqliteSiValue(...), 1, Sqlite::DETERMINISTIC);
            }
        }

        return $connection;
    }

    /** The last pattern, which was successfully checked by assertValidRegex() */
    private static ?string $last_valid_pattern = null;

    /**
     * Converts the pattern to a PCRE regex. The control character used as delimiter does not occur in real patterns, so
     * that nothing has to be escaped. A dot also matches newlines, and the pattern and value are handled as UTF-8.
     */
    private static function toPCRE(string $pattern): string
    {
        return "\x01".$pattern."\x01su";
    }

    /**
     * preg_match() only triggers a warning for invalid patterns, which is not converted to an exception in production.
     * @throws InvalidRegexException If the pattern is invalid
     */
    private static function assertValidRegex(string $pattern): void
    {
        //The other databases do not allow empty patterns either
        if ($pattern === '') {
            throw new InvalidRegexException('The pattern must not be empty');
        }

        set_error_handler(static function (int $severity, string $message): never {
            throw InvalidRegexException::fromPregError($message);
        }, E_WARNING);

        try {
            preg_match(self::toPCRE($pattern), '');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * This function emulates the MySQL regexp function for SQLite
     * @param  string  $pattern
     * @param  string  $value
     * @return int
     */
    final public static function regexp(string $pattern, ?string $value): int
    {
        if ($value === null) {
            return 0;
        }

        //This is called for every row, so only check the pattern if it has changed
        if ($pattern !== self::$last_valid_pattern) {
            self::assertValidRegex($pattern);
            self::$last_valid_pattern = $pattern;
        }

        //This is false for values which are not valid UTF-8, which do not match then
        return (int) preg_match(self::toPCRE($pattern), $value);
    }

    /**
     * Very similar to the field function, but takes the array values as a comma separated string.
     * This is needed as SQLite has a pretty low argument count limit.
     * @param  string|int|null  $value
     * @param  string  $imploded_array
     * @return int
     */
    final public static function field2(string|int|null $value, string $imploded_array): int
    {
        $array = explode(',', $imploded_array);
        return self::field($value, ...$array);
    }

    /**
     * This function emulates the MySQL field function for SQLite
     * This function returns the index (position) of the first argument in the subsequent arguments.
     * If the first argument is not found or is NULL, 0 is returned.
     * @param  string|int|null  $value
     * @return int
     */
    final public static function field(string|int|null $value, mixed ...$array): int
    {
        if ($value === null) {
            return 0;
        }

        //We are loose with the types here
        //@phpstan-ignore-next-line
        $index = array_search($value, $array, false);

        if ($index === false) {
            return 0;
        }

        return $index + 1;
    }
}
