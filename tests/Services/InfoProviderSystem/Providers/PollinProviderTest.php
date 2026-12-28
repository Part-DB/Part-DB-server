<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Services\InfoProviderSystem\Providers\PollinProvider;
use App\Settings\InfoProviderSystem\PollinSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PollinProviderTest extends TestCase
{
    private const PRODUCT_PAGE = <<<'HTML'
        <html><head>
        <meta property="product:product_link" content="https://www.pollin.de/p/example-592325">
        <meta property="og:title" content="Example">
        <meta property="og:description" content="Description">
        <meta property="og:image" content="https://www.pollin.de/image.jpg">
        <meta property="product:price:currency" content="EUR">
        <meta property="product:price:amount" content="1.95">
        </head><body><span itemprop="sku"> 592325 </span></body></html>
        HTML;

    private function createProvider(string $body, int $redirects): PollinProvider
    {
        return new PollinProvider(new MockHttpClient(new MockResponse($body, ['redirect_count' => $redirects])),
            SettingsTestHelper::createSettingsDummy(PollinSettings::class));
    }

    public function testDetailsOfTheProductPage(): void
    {
        $details = $this->createProvider(self::PRODUCT_PAGE, 2)->getDetails('592325');

        self::assertSame('592325', $details->provider_id);
        self::assertSame('Example', $details->name);
        self::assertSame('1.95', $details->vendor_infos[0]->prices[0]->price);
    }

    public function testUnknownIdIsReported(): void
    {
        //Without a redirect, the page only contains the search results
        $provider = $this->createProvider('<html><body>No results</body></html>', 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not resolve the product page');
        $provider->getDetails('999999999');
    }
}
