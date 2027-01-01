<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem;

use App\Services\InfoProviderSystem\PriceParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceParserTest extends TestCase
{
    public static function priceProvider(): \Iterator
    {
        yield ['12.50', 'EUR', false, '12.50'];
        yield ['12,50', 'EUR', false, '12.50'];
        yield ['€ 2,10', 'EUR', false, '2.10'];
        yield ['$1,234.56', 'USD', false, '1234.56'];
        yield ['1.234,56 €', 'EUR', false, '1234.56'];
        yield ['1 234,56 €', 'EUR', false, '1234.56'];
        yield ["1\u{A0}234,56 €", 'EUR', false, '1234.56'];
        yield ["CHF 1'234.50", 'CHF', false, '1234.50'];
        yield ['1,234,567', 'USD', false, '1234567'];
        yield ['₹1,23,456.78', 'INR', false, '123456.78'];
        yield ['0,123 €', 'EUR', true, '0.123'];
        yield ['0.00123', null, false, '0.00123'];
        yield ['1,234', 'EUR', false, '1.234'];
        yield ['1,234', 'EUR', true, '1234'];
        yield ['1.234', 'EUR', true, '1.234'];
        //Currencies without decimals
        yield ['¥1,234', 'JPY', false, '1234'];
        yield ['₩12,345', 'KRW', false, '12345'];
        yield ['¥12.3', 'JPY', false, '12.3'];
        yield ['from 5 €', 'EUR', false, '5'];
        yield ['12,- €', 'EUR', false, '12'];
        yield ['5', 'NOT A CURRENCY', false, '5'];
        yield ['1e-5', 'EUR', true, '0.00001'];
        yield ['.55', 'EUR', true, '0.55'];
        yield ['1.5E2', null, true, '150'];
        yield ['on request', 'EUR', false, null];
        yield ['', 'EUR', false, null];
        yield [null, 'EUR', false, null];
    }

    #[DataProvider('priceProvider')]
    public function testParse(?string $price, ?string $currency, bool $commaGroupsThousands, ?string $expected): void
    {
        self::assertSame($expected, PriceParser::parse($price, $currency, $commaGroupsThousands));
    }
}
