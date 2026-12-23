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
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Entity\Parameters;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\Parameters\PartParameter;
use PHPUnit\Framework\TestCase;

final class PartParameterTest extends TestCase
{
    public static function valueWithUnitDataProvider(): \Iterator
    {
        yield ['1', 1.0, ''];
        yield ['1 V', 1.0, 'V'];
        yield ['1.23', 1.23, ''];
        yield ['1.23 V', 1.23, 'V'];
    }

    public static function formattedValueDataProvider(): \Iterator
    {
        yield ['Text Test', null, null, null, 'V', 'Text Test'];
        yield ['10.23 V', null, 10.23, null, 'V', ''];
        yield ['10.23 V [Text]', null, 10.23, null, 'V', 'Text'];
        yield ['max. 10.23 V', null, null, 10.23, 'V', ''];
        yield ['max. 10.23 [Text]', null, null, 10.23, '', 'Text'];
        yield ['min. 10.23 V', 10.23, null, null, 'V', ''];
        yield ['10.23 V ... 11 V', 10.23, null, 11, 'V', ''];
        yield ['10.23 V (9 V ... 11 V)', 9, 10.23, 11, 'V', ''];
        yield ['10.23 V (9 V ... 11 V) [Test]', 9, 10.23, 11, 'V', 'Test'];
    }

    public static function formattedValueWithLatexDataProvider(): \Iterator
    {
        yield ['Text Test', null, null, null, 'V', 'Text Test'];
        yield ['10.23 $\mathrm{V}$', null, 10.23, null, 'V', ''];
        yield ['10.23 $\mathrm{V}$ [Text]', null, 10.23, null, 'V', 'Text'];
        yield ['max. 10.23 $\mathrm{V}$', null, null, 10.23, 'V', ''];
        yield ['max. 10.23 [Text]', null, null, 10.23, '', 'Text'];
        yield ['min. 10.23 $\mathrm{V}$', 10.23, null, null, 'V', ''];
        yield ['10.23 $\mathrm{V}$ ... 11 $\mathrm{V}$', 10.23, null, 11, 'V', ''];
        yield ['10.23 $\mathrm{V}$ (9 $\mathrm{V}$ ... 11 $\mathrm{V}$)', 9, 10.23, 11, 'V', ''];
        yield ['10.23 $\mathrm{V}$ (9 $\mathrm{V}$ ... 11 $\mathrm{V}$) [Test]', 9, 10.23, 11, 'V', 'Test'];
    }

    #[DataProvider('valueWithUnitDataProvider')]
    public function testGetValueMinWithUnit(string $expected, float $value, string $unit): void
    {
        $param = new PartParameter();
        $param->setUnit($unit);
        $param->setValueMin($value);
        $this->assertSame($expected, $param->getValueMinWithUnit());
    }

    #[DataProvider('valueWithUnitDataProvider')]
    public function testGetValueMaxWithUnit(string $expected, float $value, string $unit): void
    {
        $param = new PartParameter();
        $param->setUnit($unit);
        $param->setValueMax($value);
        $this->assertSame($expected, $param->getValueMaxWithUnit());
    }

    #[DataProvider('valueWithUnitDataProvider')]
    public function testGetValueTypicalWithUnit(string $expected, float $value, string $unit): void
    {
        $param = new PartParameter();
        $param->setUnit($unit);
        $param->setValueTypical($value);
        $this->assertSame($expected, $param->getValueTypicalWithUnit());
    }

    /**
     *
     * @param float $min
     * @param float $typical
     * @param float $max
     */
    #[DataProvider('formattedValueDataProvider')]
    public function testGetFormattedValue(string $expected, ?float $min, ?float $typical, ?float $max, string $unit, string $text): void
    {
        $param = new PartParameter();
        $param->setUnit($unit);
        $param->setValueMin($min);
        $param->setValueTypical($typical);
        $param->setValueMax($max);
        $param->setValueText($text);
        $this->assertSame($expected, $param->getFormattedValue());
    }

    /**
     *
     * @param float $min
     * @param float $typical
     * @param float $max
     */
    #[DataProvider('formattedValueWithLatexDataProvider')]
    public function testGetFormattedValueWithLatex(string $expected, ?float $min, ?float $typical, ?float $max, string $unit, string $text): void
    {
        $param = new PartParameter();
        $param->setUnit($unit);
        $param->setValueMin($min);
        $param->setValueTypical($typical);
        $param->setValueMax($max);
        $param->setValueText($text);
        $this->assertSame($expected, $param->getFormattedValue(true));
    }

    public function testFormattedValueWithZeroAsLimit(): void
    {
        $param = new PartParameter();
        $param->setValueTypical(5);
        $param->setValueMin(0);
        $this->assertSame('5 (min. 0)', $param->getFormattedValue());

        $param->setValueMin(null);
        $param->setValueMax(0);
        $this->assertSame('5 (max. 0)', $param->getFormattedValue());
    }
}
