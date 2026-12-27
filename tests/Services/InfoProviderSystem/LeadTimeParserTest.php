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

namespace App\Tests\Services\InfoProviderSystem;

use App\Services\InfoProviderSystem\LeadTimeParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeadTimeParserTest extends TestCase
{
    public static function textProvider(): \Generator
    {
        //Mouser
        yield ['84 Days', null, 84];
        //TrustedParts (free text availability of the distributors)
        yield ['Factory Lead Time: 30 Weeks', null, 210];
        yield ['factory lead time: 182 days', null, 182];
        yield ['Lead time 2,5 weeks', null, 18];
        yield ['3 Months', null, 92];
        yield ['12 wks', null, 84];
        //Providers answer in the language of the API account (Mouser with a German account)
        yield ['182 Tage', null, 182];
        yield ['1 Tag', null, 1];
        yield ['16 Wochen', null, 112];
        yield ['1 Woche', null, 7];
        yield ['3 Monate', null, 92];
        //Digikey states the weeks as a plain number
        yield ['16', 'weeks', 112];
        yield ['10', 'days', 10];
        //A plain number is only accepted with a default unit
        yield ['16', null, null];
        //No lead time at all
        yield ['In Stock', null, null];
        yield ['', 'weeks', null];
        yield [null, 'weeks', null];
        //Zero means unknown, and placeholders like "999 Weeks" are no statements
        yield ['0 Days', null, null];
        yield ['999 Weeks', null, null];
    }

    #[DataProvider('textProvider')]
    public function testParseToDays(?string $text, ?string $default_unit, ?int $expected): void
    {
        $this->assertSame($expected, LeadTimeParser::parseToDays($text, $default_unit));
    }

    public function testRoundsUpToWholeDays(): void
    {
        //Floating point noise must not add a day
        $this->assertSame(7, LeadTimeParser::toDays(1.0, 'weeks'));
        $this->assertSame(2, LeadTimeParser::toDays(1.2, 'days'));
    }

    public function testUnknownUnitThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LeadTimeParser::toDays(1.0, 'years');
    }
}
