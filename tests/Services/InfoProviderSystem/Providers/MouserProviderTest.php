<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Services\InfoProviderSystem\Providers\MouserProvider;
use App\Settings\InfoProviderSystem\MouserSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class MouserProviderTest extends TestCase
{
    public function testLocalizedPrices(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(MouserSettings::class);
        $settings->apiKey = 'test';
        $provider = new MouserProvider(new MockHttpClient(new JsonMockResponse(['SearchResults' => ['NumberOfResult' => 1, 'Parts' => [[
            'MouserPartNumber' => '511-X',
            'ManufacturerPartNumber' => 'X',
            'Manufacturer' => 'ACME',
            'Description' => 'Test',
            'Category' => 'Test',
            'ImagePath' => null,
            'DataSheetUrl' => null,
            'ProductDetailUrl' => 'https://www.mouser.com/x',
            'LifecycleStatus' => null,
            'PriceBreaks' => [
                ['Quantity' => 1, 'Price' => '¥1,234', 'Currency' => 'JPY'],
                ['Quantity' => 10, 'Price' => '$1,234.56', 'Currency' => 'USD'],
                ['Quantity' => 100, 'Price' => '0,55 €', 'Currency' => 'EUR'],
                ['Quantity' => 1000, 'Price' => 'Quote', 'Currency' => 'EUR'],
            ],
        ]]]])), $settings);

        $prices = $provider->getDetails('511-X')->vendor_infos[0]->prices;
        self::assertSame(['1234', '1234.56', '0.55'], array_column($prices, 'price'));
    }
}
