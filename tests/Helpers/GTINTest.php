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

    public static function equivalentFormsProvider(): \Generator
    {
        $upc = ['123456789012', '0123456789012', '00123456789012'];
        foreach ($upc as $form) {
            yield 'UPC as '.strlen($form).' digits' => [$form, $upc];
        }
        yield 'EAN' => ['4006381333900', ['4006381333900', '04006381333900']];
        yield 'GTIN-8' => ['12345670', ['12345670', '000012345670', '0000012345670', '00000012345670']];
        yield 'outer pack' => ['12345678901231', ['12345678901231']];
        yield 'invalid' => ['0123456789013', ['0123456789013']];
    }

    /** @param string[] $expected */
    #[DataProvider('equivalentFormsProvider')]
    public function testGetEquivalentForms(string $gtin, array $expected): void
    {
        self::assertSame($expected, GTIN::getEquivalentForms($gtin));
    }

    public static function kindProvider(): \Generator
    {
        yield 'normal item' => ['4006381333900', null];
        yield 'normal UPC' => ['123456789012', null];
        yield 'normal GTIN-8' => ['12345670', null];
        yield 'book' => ['9783161484100', GTIN::KIND_BOOK];
        yield 'sheet music' => ['9790260000438', GTIN::KIND_SHEET_MUSIC];
        yield 'periodical' => ['9770317847001', GTIN::KIND_PERIODICAL];
        yield 'internal EAN' => ['2000000000008', GTIN::KIND_INTERNAL];
        yield 'internal UPC' => ['400000000008', GTIN::KIND_INTERNAL];
        yield 'internal GTIN-8' => ['20000004', GTIN::KIND_INTERNAL];
        yield 'invalid' => ['9783161484101', null];
    }

    #[DataProvider('kindProvider')]
    public function testGetKind(string $gtin, ?string $expected): void
    {
        self::assertSame($expected, GTIN::getKind($gtin));
    }

    public function testPackaging(): void
    {
        self::assertSame(GTIN::PACKAGING_OUTER_PACK, GTIN::getPackaging('12345678901231'));
        self::assertSame('2345678901234', GTIN::getContainedGTIN('12345678901231'));

        self::assertSame(GTIN::PACKAGING_VARIABLE_MEASURE, GTIN::getPackaging('90000000000003'));
        self::assertNull(GTIN::getContainedGTIN('90000000000003'));

        foreach (['04006381333900', '4006381333900', '12345678901230'] as $gtin) {
            self::assertNull(GTIN::getPackaging($gtin));
            self::assertNull(GTIN::getContainedGTIN($gtin));
        }
    }
}
