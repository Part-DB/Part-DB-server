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

namespace App\Tests\Settings\BehaviorSettings;

use App\Services\ValueHistory\ValueHistoryMetric;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValueHistorySettingsTest extends TestCase
{
    public static function parameterPatternProvider(): \Generator
    {
        yield 'exact name' => ["Voltage", 'voltage', true];
        yield 'other name' => ["Voltage", 'Voltage max', false];
        yield 'star' => ["Supplier: *", 'Supplier: Stock', true];
        yield 'star at the start' => ["*stock", 'Supplier stock', true];
        yield 'question mark' => ["V?", 'Vf', true];
        yield 'question mark is one character' => ["V?", 'Vce', false];
        yield 'regex characters are literal' => ["I (max)", 'I (max)', true];
        yield 'several lines' => ["Voltage\r\n\n  Current  \n", 'current', true];
        yield 'no patterns' => ["", 'Voltage', false];
    }

    #[DataProvider('parameterPatternProvider')]
    public function testParameterPatterns(string $parameters, string $name, bool $matches): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(ValueHistorySettings::class);
        $settings->parameters = $parameters;

        $matched = false;
        foreach ($settings->getParameterPatterns() as $pattern) {
            $matched = $matched || preg_match($pattern, $name) === 1;
        }
        $this->assertSame($matches, $matched);
    }

    public function testPriceQuantities(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(ValueHistorySettings::class);
        $this->assertSame([1.0], $settings->getRecordedPriceQuantities());

        $settings->priceQuantities = ' 1, 100,1000 , 100, 0, 2.5';
        $this->assertSame([1.0, 100.0, 1000.0, 2.5], $settings->getRecordedPriceQuantities());
    }

    public function testIsRecorded(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(ValueHistorySettings::class);
        $settings->metrics = [ValueHistoryMetric::INSTOCK];
        $this->assertTrue($settings->isRecorded(ValueHistoryMetric::INSTOCK));
        $this->assertFalse($settings->isRecorded(ValueHistoryMetric::SUPPLIER_STOCK));

        $settings->enabled = false;
        $this->assertFalse($settings->isRecorded(ValueHistoryMetric::INSTOCK));
    }
}
