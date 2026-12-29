<?php

declare(strict_types=1);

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
namespace App\Exceptions;

use Doctrine\DBAL\Exception\DriverException;
use ErrorException;

class InvalidRegexException extends \RuntimeException
{
    /** The error of MariaDB and MySQL before 8.0 */
    private const MYSQL_REGEXP_ERROR = 1139;

    /** The first and last code of the consecutive ER_REGEXP_* errors of MySQL since 8.0 */
    private const MYSQL8_REGEXP_ERROR_MIN = 3684;
    private const MYSQL8_REGEXP_ERROR_MAX = 3700;

    /** ER_REGEXP_INVALID_CAPTURE_GROUP_NAME, ER_REGEXP_INVALID_FLAG and ER_REGEX_NUMBER_TOO_BIG of MySQL */
    private const MYSQL8_OTHER_REGEXP_ERRORS = [3887, 3900, 4007];

    /** The SQLSTATE of PostgreSQL for invalid_regular_expression */
    private const POSTGRESQL_REGEXP_SQLSTATE = '2201B';

    public function __construct(private readonly ?string $reason = null)
    {
        parent::__construct('Invalid regular expression');
    }

    /**
     * Returns the reason for the exception (what the regex driver deemed invalid)
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * Creates a new exception from a driver exception happening, when the database encounters an invalid regex
     */
    public static function fromDriverException(DriverException $exception): self
    {
        if (!self::isRegexError($exception)) {
            throw new \InvalidArgumentException('The given exception was not caused by an invalid regex', 0, $exception);
        }

        //Reason is the part after the error code (MySQL) or the first line after the severity (PostgreSQL)
        $reason = $exception->getSQLState() === self::POSTGRESQL_REGEXP_SQLSTATE
            ? preg_replace('/^.*?ERROR:\s*([^\n]*).*$/s', '$1', $exception->getMessage())
            : preg_replace('/^.*?\b'.$exception->getCode().' /s', '', $exception->getMessage());

        return new self($reason);
    }

    /**
     * Checks if the given exception was caused by a regex, which the database deemed invalid
     */
    public static function isRegexError(DriverException $exception): bool
    {
        $code = $exception->getCode();

        return $exception->getSQLState() === self::POSTGRESQL_REGEXP_SQLSTATE
            || $code === self::MYSQL_REGEXP_ERROR
            || ($code >= self::MYSQL8_REGEXP_ERROR_MIN && $code <= self::MYSQL8_REGEXP_ERROR_MAX)
            || in_array($code, self::MYSQL8_OTHER_REGEXP_ERRORS, true);
    }

    /**
     * Creates a new exception from the errorException thrown by mb_ereg
     */
    public static function fromMBRegexError(ErrorException $ex): self
    {
        //Ensure that the error is really a mb_ereg error
        if ($ex->getSeverity() !== E_WARNING || !str_contains($ex->getMessage(), 'mb_ereg()')) {
            throw new \InvalidArgumentException('The given exception is not a mb_ereg error', 0, $ex);
        }

        //Reason is the part after the erorr code
        $reason = preg_replace('/^.*mb_ereg\(\): /', '', $ex->getMessage());

        return new self($reason);
    }
}
