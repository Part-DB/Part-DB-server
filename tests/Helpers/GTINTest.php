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


namespace App\Tests\Helpers;

use App\Helpers\GTIN;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GTINTest extends TestCase
{
    public static function gtinProvider(): \Generator
    {
        yield 'GTIN-8' => ['12345670', 'GTIN-8', true];
        yield 'GTIN-12' => ['123456789012', 'GTIN-12', true];
        yield 'GTIN-13' => ['1234567890128', 'GTIN-13', true];
        yield 'GTIN-14' => ['12345678901231', 'GTIN-14', true];
        yield 'ISBN-13' => ['9783161484100', 'GTIN-13', true];
        yield 'check digit 0' => ['4006381333900', 'GTIN-13', true];
        yield 'wrong check digit GTIN-8' => ['12345671', 'GTIN-8', false];
        yield 'wrong check digit GTIN-13' => ['1234567890123', 'GTIN-13', false];
        yield 'empty' => ['', null, false];
        yield 'wrong length' => ['12345678901', null, false];
        yield 'non-numeric' => ['ABCDEFGHIJKLM', null, false];
        yield 'whitespace' => ['1234567890128 ', null, false];
    }

    #[DataProvider('gtinProvider')]
    public function testGTIN(string $gtin, ?string $type, bool $valid): void
    {
        self::assertSame($type, GTIN::getType($gtin));
        self::assertSame($valid, GTIN::isValid($gtin));
    }
}
