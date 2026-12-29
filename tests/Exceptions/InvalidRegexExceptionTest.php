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

namespace App\Tests\Exceptions;

use App\Doctrine\Middleware\SQLiteRegexExtensionMiddlewareDriver;
use App\Exceptions\InvalidRegexException;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvalidRegexExceptionTest extends TestCase
{
    private function createException(string $message, ?string $sqlState, int $code): DriverException
    {
        return new DriverException(new class($message, $sqlState, $code) extends AbstractException {}, null);
    }

    public static function regexErrorProvider(): \Iterator
    {
        yield 'MariaDB' => ["SQLSTATE[42000]: Syntax error or access violation: 1139 Regex error 'missing )'", '42000', 1139, "Regex error 'missing )'"];
        yield 'MySQL 8' => ['SQLSTATE[HY000]: General error: 3691 Mismatched parenthesis in regular expression.', 'HY000', 3691, 'Mismatched parenthesis in regular expression.'];
        yield 'PostgreSQL' => ["SQLSTATE[2201B]: Invalid regular expression: 7 ERROR:  invalid regular expression: parentheses () not balanced\nCONTEXT: x", '2201B', 7, 'invalid regular expression: parentheses () not balanced'];
    }

    #[DataProvider('regexErrorProvider')]
    public function testFromDriverException(string $message, string $sqlState, int $code, string $reason): void
    {
        $exception = $this->createException($message, $sqlState, $code);

        self::assertTrue(InvalidRegexException::isRegexError($exception));
        self::assertSame($reason, InvalidRegexException::fromDriverException($exception)->getReason());
    }

    public function testOtherErrorsAreNoRegexErrors(): void
    {
        $exception = $this->createException('SQLSTATE[42S02]: Base table or view not found: 1146 Table', '42S02', 1146);
        self::assertFalse(InvalidRegexException::isRegexError($exception));

        $this->expectException(\InvalidArgumentException::class);
        InvalidRegexException::fromDriverException($exception);
    }

    public function testInvalidRegexOnSQLite(): void
    {
        self::assertSame(1, SQLiteRegexExtensionMiddlewareDriver::regexp('^a', 'abc'));
        self::assertSame(0, SQLiteRegexExtensionMiddlewareDriver::regexp('^b', 'abc'));

        //The error must also be reported for repeated calls
        foreach (['([', '([', ''] as $pattern) {
            try {
                SQLiteRegexExtensionMiddlewareDriver::regexp($pattern, 'abc');
                self::fail('Expected an InvalidRegexException');
            } catch (InvalidRegexException $exception) {
                self::assertNotEmpty($exception->getReason());
                self::assertStringNotContainsString('preg_match', $exception->getReason());
            }
        }
    }
}
