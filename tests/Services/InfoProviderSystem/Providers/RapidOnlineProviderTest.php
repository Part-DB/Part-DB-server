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

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Entity\Parts\ManufacturingStatus;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\ProviderInfoDTO;
use App\Services\InfoProviderSystem\Providers\ProviderCapabilities;
use App\Services\InfoProviderSystem\Providers\RapidOnlineProvider;
use App\Settings\InfoProviderSystem\RapidOnlineSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RapidOnlineProviderTest extends TestCase
{
    private const PRODUCT_URL = 'https://www.rapidonline.com/100r-0-25w-royal-ohm-metal-film-resistor-box-of-1000-62-3039';

    private RapidOnlineSettings $settings;
    private RapidOnlineProvider $provider;
    private MockHttpClient $httpClient;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->httpClient = new MockHttpClient();
        $this->cache = new ArrayAdapter();
        $this->settings = SettingsTestHelper::createSettingsDummy(RapidOnlineSettings::class);
        $this->settings->enabled = true;
        //The tests should not wait between the requests
        $this->settings->requestDelay = 0;
        $this->provider = new RapidOnlineProvider($this->httpClient, $this->settings, $this->cache);
    }

    /**
     * The schema.org product of a product page (taken from a real product page)
     */
    private function jsonLdProduct(): array
    {
        return [
            '@context' => 'https://schema.org/',
            '@type' => 'Product',
            'name' => '100r 0.25W Royal Ohm Metal Film Resistor Box of 1000',
            'image' => 'https://static.rapidonline.com/catalogueimages/product/62/30/s62-3039p01ws.jpg',
            'description' => 'Royal Ohm - MF0W4FF1000A10 - 100r 0.25W Royal Ohm Metal Film Resistor Box of 1000',
            'sku' => '62-3039',
            'mpn' => 'MF0W4FF1000A10',
            'brand' => ['@type' => 'Brand', 'name' => 'Royal Ohm'],
            'category' => 'Metal Film Resistors',
            'additionalProperty' => [
                ['@type' => 'PropertyValue', 'name' => 'Type', 'value' => 'Metal film resistor'],
                ['@type' => 'PropertyValue', 'name' => 'Resistance', 'value' => '100&Omega;'],
                ['@type' => 'PropertyValue', 'name' => 'Tolerance', 'value' => '1%'],
                ['@type' => 'PropertyValue', 'name' => 'Power Rating', 'value' => '0.25W'],
            ],
            'offers' => [
                '@type' => 'Offer',
                'url' => self::PRODUCT_URL,
                'priceCurrency' => 'GBP',
                'price' => 16.37,
                'availability' => 'https://schema.org/InStock',
            ],
        ];
    }

    /**
     * The data of the product, which the page passes to the scripts of the shop (from a real product page)
     */
    private function shopData(): array
    {
        return [
            'ProductCode' => '62-3039',
            'ManuPartNo' => 'MF0W4FF1000A10',
            'IsDiscontinued' => false,
            'PriceOnApplication' => false,
            'AvailableStock' => 25,
            'Weight' => 302.95,
            'PieceConversionFactor' => 1000.0,
            'Prices' => [
                ['Quantity' => 1, 'UnitPrice' => 16.37, 'WasPrice' => 0.0],
                ['Quantity' => 3, 'UnitPrice' => 14.29, 'WasPrice' => 0.0],
                ['Quantity' => 5, 'UnitPrice' => 13.7, 'WasPrice' => 0.0],
                ['Quantity' => 10, 'UnitPrice' => 12.82, 'WasPrice' => 0.0],
            ],
        ];
    }

    private const DEFAULT_PRICE_ROWS = [['1+', '&#xA3;16.37'], ['3+', '&#xA3;14.29'], ['10+', '&#xA3;12.82']];
    private const DEFAULT_DATASHEETS = '<a class="dataSheetItem" href="//static.rapidonline.com/pdf/551117_v1.pdf" target="_blank" rel="nofollow">'
        . '<div class="icon"></div><label>Technical Specification</label></a>';

    /**
     * Builds a product page, trimmed down to the parts the provider reads.
     * @param  array|null  $jsonLd The JSON-LD product (null for a page without product)
     * @param  array|null  $shopData The data for the scripts of the shop (null if the page has none)
     * @param  array  $priceRows The rows of the price table ([quantity, price] as HTML)
     * @param  string  $datasheets The HTML of the datasheet tab
     * @param  bool  $semicolon Whether the JSON-LD product ends with the stray semicolon of the real page
     */
    private function productPage(?array $jsonLd = null, ?array $shopData = [], array $priceRows = self::DEFAULT_PRICE_ROWS,
        string $datasheets = self::DEFAULT_DATASHEETS, bool $semicolon = true, ?array $breadcrumbs = null): string
    {
        $jsonLd ??= $this->jsonLdProduct();
        $breadcrumbs ??= [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => 'https://www.rapidonline.com'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Components', 'item' => 'https://www.rapidonline.com/components'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => 'Passives', 'item' => 'https://www.rapidonline.com/passives'],
                ['@type' => 'ListItem', 'position' => 4, 'name' => 'Resistors', 'item' => 'https://www.rapidonline.com/resistors'],
            ],
        ];

        $rows = '';
        foreach ($priceRows as [$quantity, $price]) {
            $rows .= "<tr><td>$quantity</td><td><strong>$price</strong></td></tr>\n";
        }

        //The data for the shop's scripts is a line of a JavaScript object
        $shop = $shopData === null ? '' : "var x = {\n    Qty: 1,\n    Product: " . json_encode($shopData === [] ? $this->shopData() : $shopData) . "\n};";

        return '<html><head>'
            . '<script type="application/ld+json">' . json_encode($breadcrumbs) . '</script>'
            . ($jsonLd === [] ? '' : '<script type="application/ld+json">' . json_encode($jsonLd) . ($semicolon ? ';' : '') . '</script>')
            . '</head><body>'
            . '<table class="largePriceTable striped mComponents"><thead><tr><th>Qty</th><th>Unit Price (Ex VAT)</th></tr></thead>'
            . $rows . '</table>'
            . '<div id="dataSheets" class="tabs-panel">' . $datasheets . '</div>'
            . '<script>' . $shop . '</script>'
            . '</body></html>';
    }

    /**
     * The response of the shop's search, if it redirected us to a page
     */
    private function redirectedResponse(string $body, string $url = self::PRODUCT_URL): MockResponse
    {
        return new MockResponse($body, ['http_code' => 200, 'url' => $url, 'redirect_count' => 2]);
    }

    /**
     * The response of the shop's search, if it did not redirect us (the result list is rendered client side)
     */
    private function resultListResponse(): MockResponse
    {
        return new MockResponse('<html><body>{{mpn}}</body></html>', [
            'http_code' => 200,
            'url' => 'https://www.rapidonline.com/search?query=resistor',
            'redirect_count' => 0,
        ]);
    }

    /**
     * Lets the shop answer every request with a redirect to the given product page
     */
    private function respondWith(string $body, string $url = self::PRODUCT_URL): void
    {
        $this->httpClient->setResponseFactory(fn(): MockResponse => $this->redirectedResponse($body, $url));
    }

    private function details(string $page): PartDetailDTO
    {
        $this->respondWith($page);

        return $this->provider->getDetails('62-3039');
    }

    public function testGetProviderInfo(): void
    {
        $info = $this->provider->getProviderInfo();
        $this->assertInstanceOf(ProviderInfoDTO::class, $info);
        $this->assertSame('rapidonline', $info->key);
        $this->assertSame('Rapid Electronics', $info->name);
        $this->assertSame(RapidOnlineSettings::class, $info->settingsClass);
        $this->assertContains(ProviderCapabilities::PRICE, $info->capabilities);
        $this->assertContains(ProviderCapabilities::PARAMETERS, $info->capabilities);
        $this->assertContains(ProviderCapabilities::STOCK_LEVEL, $info->capabilities);
    }

    public function testIsActive(): void
    {
        $this->assertTrue($this->provider->isActive());
        $this->settings->enabled = false;
        $this->assertFalse($this->provider->isActive());
    }

    public function testSearchByOrderCode(): void
    {
        $requestedUrl = null;
        $this->httpClient->setResponseFactory(function (string $method, string $url) use (&$requestedUrl): MockResponse {
            $requestedUrl = $url;
            return $this->redirectedResponse($this->productPage());
        });

        $results = $this->provider->searchByKeyword('62-3039');

        $this->assertSame('https://www.rapidonline.com/search?query=62-3039', $requestedUrl);
        $this->assertCount(1, $results);
        $this->assertSame('rapidonline', $results[0]->provider_key);
        $this->assertSame('62-3039', $results[0]->provider_id);
        $this->assertSame('100r 0.25W Royal Ohm Metal Film Resistor Box of 1000', $results[0]->name);
        $this->assertSame('MF0W4FF1000A10', $results[0]->mpn);
    }

    public function testSearchByMpn(): void
    {
        $requestedUrl = null;
        $this->httpClient->setResponseFactory(function (string $method, string $url) use (&$requestedUrl): MockResponse {
            $requestedUrl = $url;
            return $this->redirectedResponse($this->productPage());
        });

        $results = $this->provider->searchByKeyword('MF0W4FF1000A10');

        $this->assertSame('https://www.rapidonline.com/search?query=MF0W4FF1000A10', $requestedUrl);
        //The order code of the product differs from the search term, which is fine for a search
        $this->assertCount(1, $results);
        $this->assertSame('62-3039', $results[0]->provider_id);
    }

    public function testSearchWithoutRedirectReturnsNothing(): void
    {
        $this->httpClient->setResponseFactory(fn(): MockResponse => $this->resultListResponse());

        $this->assertSame([], $this->provider->searchByKeyword('resistor'));
    }

    public function testSearchRedirectedToSearchPageReturnsNothing(): void
    {
        $this->respondWith('<html><body>{{mpn}}</body></html>', 'https://www.rapidonline.com/search?query=resistor');

        $this->assertSame([], $this->provider->searchByKeyword('resistor'));
    }

    public function testSearchRedirectedToPageWithoutProductReturnsNothing(): void
    {
        //E.g. a category page
        $this->respondWith($this->productPage(jsonLd: []), 'https://www.rapidonline.com/resistors');

        $this->assertSame([], $this->provider->searchByKeyword('resistors'));
    }

    public function testSearchWithEmptyKeywordSendsNoRequest(): void
    {
        $this->httpClient->setResponseFactory(function (): MockResponse {
            $this->fail('No request should be sent for an empty keyword');
        });

        $this->assertSame([], $this->provider->searchByKeyword('   '));
    }

    public function testSearchByProductUrlUsesOrderCode(): void
    {
        $requestedUrl = null;
        $this->httpClient->setResponseFactory(function (string $method, string $url) use (&$requestedUrl): MockResponse {
            $requestedUrl = $url;
            return $this->redirectedResponse($this->productPage());
        });

        $this->provider->searchByKeyword(self::PRODUCT_URL);

        $this->assertSame('https://www.rapidonline.com/search?query=62-3039', $requestedUrl);
    }

    #[DataProvider('nonProductUrlProvider')]
    public function testSearchByUrlWhichIsNoProductSendsNoRequest(string $url): void
    {
        $this->httpClient->setResponseFactory(function (): MockResponse {
            $this->fail('No request should be sent for a URL which is not a product page');
        });

        $this->assertSame([], $this->provider->searchByKeyword($url));
    }

    public static function nonProductUrlProvider(): \Generator
    {
        yield 'category page' => ['https://www.rapidonline.com/resistors'];
        yield 'other website' => ['https://www.example.com/some-part-12-3456'];
    }

    public function testGetDetails(): void
    {
        $part = $this->details($this->productPage());

        $this->assertSame('62-3039', $part->provider_id);
        $this->assertSame('Royal Ohm', $part->manufacturer);
        $this->assertSame('MF0W4FF1000A10', $part->mpn);
        $this->assertSame('Components -> Passives -> Resistors', $part->category);
        $this->assertSame(self::PRODUCT_URL, $part->provider_url);
        $this->assertSame('https://static.rapidonline.com/catalogueimages/product/62/30/s62-3039p01ws.jpg', $part->preview_image_url);
        //Being in stock does not tell whether the manufacturer still makes the part
        $this->assertSame(ManufacturingStatus::NOT_SET, $part->manufacturing_status);
        //The weight is in grams
        $this->assertSame(302.95, $part->mass);
        $this->assertSame('Sold as a pack of 1000 pieces. The prices are per pack.', $part->notes);

        //Datasheets: Protocol relative links are made absolute
        $this->assertCount(1, $part->datasheets);
        $this->assertSame('https://static.rapidonline.com/pdf/551117_v1.pdf', $part->datasheets[0]->url);
        $this->assertSame('Technical Specification', $part->datasheets[0]->name);

        //Parameters: HTML entities (like &Omega;) are decoded, and the unit is split off
        $this->assertCount(4, $part->parameters);
        $this->assertSame('Resistance', $part->parameters[1]->name);
        $this->assertSame(100.0, $part->parameters[1]->value_typ);
        $this->assertSame('Ω', $part->parameters[1]->unit);
    }

    public function testGetDetailsUsesPriceDataOfShop(): void
    {
        $part = $this->details($this->productPage());

        $this->assertCount(1, $part->vendor_infos);
        $purchaseInfo = $part->vendor_infos[0];
        $this->assertSame('Rapid Electronics', $purchaseInfo->distributor_name);
        $this->assertSame('62-3039', $purchaseInfo->order_number);
        $this->assertSame(self::PRODUCT_URL, $purchaseInfo->product_url);
        $this->assertFalse($purchaseInfo->prices_include_vat);
        $this->assertSame(25.0, $purchaseInfo->available_amount);

        //All 4 price breaks of the shop's data (not the 3 of the price table), in GBP, without VAT
        $this->assertCount(4, $purchaseInfo->prices);
        $this->assertSame(1.0, $purchaseInfo->prices[0]->minimum_discount_amount);
        $this->assertSame('16.37', $purchaseInfo->prices[0]->price);
        $this->assertSame('GBP', $purchaseInfo->prices[0]->currency_iso_code);
        $this->assertSame(5.0, $purchaseInfo->prices[2]->minimum_discount_amount);
        $this->assertSame('13.7', $purchaseInfo->prices[2]->price);
    }

    public function testGetDetailsReadsPriceTableWithoutShopData(): void
    {
        $part = $this->details($this->productPage(shopData: null));

        $purchaseInfo = $part->vendor_infos[0];
        $this->assertNull($purchaseInfo->available_amount);
        $this->assertNull($part->mass);
        $this->assertNull($part->notes);
        $this->assertCount(3, $purchaseInfo->prices);
        $this->assertSame('14.29', $purchaseInfo->prices[1]->price);
        $this->assertSame(10.0, $purchaseInfo->prices[2]->minimum_discount_amount);
    }

    public function testPriceTableRowsWithPromotionThousandsSeparatorsAndNonBreakingSpaces(): void
    {
        $part = $this->details($this->productPage(shopData: null, priceRows: [
            ['1+', '<s>&#xA3;18.00</s> &#xA3;16.37'],
            ['5&nbsp;+', '&#xA3;&nbsp;14.29'],
            ['1,000+', '&#xA3;1,012.82'],
            ['not a quantity', '&#xA3;1.00'],
            ['10+', 'POA'],
        ]));

        $prices = $part->vendor_infos[0]->prices;
        $this->assertCount(3, $prices);
        //The current price of a promotion is the last one
        $this->assertSame(1.0, $prices[0]->minimum_discount_amount);
        $this->assertSame('16.37', $prices[0]->price);
        $this->assertSame(5.0, $prices[1]->minimum_discount_amount);
        $this->assertSame('14.29', $prices[1]->price);
        $this->assertSame(1000.0, $prices[2]->minimum_discount_amount);
        $this->assertSame('1012.82', $prices[2]->price);
    }

    public function testGetDetailsFallsBackToJsonLdPrice(): void
    {
        $part = $this->details($this->productPage(shopData: null, priceRows: []));

        $prices = $part->vendor_infos[0]->prices;
        $this->assertCount(1, $prices);
        $this->assertSame(1.0, $prices[0]->minimum_discount_amount);
        $this->assertSame('16.37', $prices[0]->price);
        $this->assertSame('GBP', $prices[0]->currency_iso_code);
    }

    public function testZeroPriceIsNoPrice(): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['offers']['price'] = 0;

        $part = $this->details($this->productPage(jsonLd: $jsonLd, shopData: null, priceRows: []));

        $this->assertSame([], $part->vendor_infos[0]->prices);
    }

    public function testPriceOnApplicationHasNoPrices(): void
    {
        $shopData = ['PriceOnApplication' => true] + $this->shopData();

        $part = $this->details($this->productPage(shopData: $shopData));

        $this->assertSame([], $part->vendor_infos[0]->prices);
    }

    public function testDiscontinuedProduct(): void
    {
        $shopData = ['IsDiscontinued' => true] + $this->shopData();

        $part = $this->details($this->productPage(shopData: $shopData));

        $this->assertSame(ManufacturingStatus::DISCONTINUED, $part->manufacturing_status);
    }

    public function testDiscontinuedAvailabilityOfJsonLd(): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['offers']['availability'] = 'https://schema.org/Discontinued';

        $part = $this->details($this->productPage(jsonLd: $jsonLd, shopData: null));

        $this->assertSame(ManufacturingStatus::DISCONTINUED, $part->manufacturing_status);
    }

    #[DataProvider('availabilityWithoutStatusProvider')]
    public function testShopAvailabilityIsNotAManufacturingStatus(string $availability): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['offers']['availability'] = $availability;

        $part = $this->details($this->productPage(jsonLd: $jsonLd, shopData: null));

        $this->assertSame(ManufacturingStatus::NOT_SET, $part->manufacturing_status);
    }

    public static function availabilityWithoutStatusProvider(): \Generator
    {
        yield 'in stock' => ['https://schema.org/InStock'];
        yield 'back order' => ['https://schema.org/BackOrder'];
        yield 'limited availability' => ['https://schema.org/LimitedAvailability'];
        yield 'out of stock' => ['https://schema.org/OutOfStock'];
    }

    public function testProductWithoutDatasheets(): void
    {
        $part = $this->details($this->productPage(datasheets: ''));

        $this->assertSame([], $part->datasheets);
    }

    public function testDatasheetLinksAreNormalized(): void
    {
        $part = $this->details($this->productPage(datasheets:
            '<a class="dataSheetItem" href="/pdf/1.pdf"><label>Absolute path</label></a>'
            . '<a class="dataSheetItem" href="pdf/2.pdf"></a>'
            . '<a class="dataSheetItem" href="javascript:alert(1)"><label>Script</label></a>'
            . '<a class="dataSheetItem" href="//static.rapidonline.com/pdf/3.pdf"><label>Same</label></a>'
            . '<a class="dataSheetItem" href="//static.rapidonline.com/pdf/3.pdf"><label>Duplicate</label></a>'
            . '<a class="dataSheetItem" href=""></a>'
        ));

        $urls = array_map(fn($file) => $file->url, $part->datasheets);
        $this->assertSame([
            'https://www.rapidonline.com/pdf/1.pdf',
            'https://www.rapidonline.com/pdf/2.pdf',
            'https://static.rapidonline.com/pdf/3.pdf',
        ], $urls);
        $this->assertNull($part->datasheets[1]->name);
    }

    public function testProtocolRelativeImageIsMadeAbsolute(): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['image'] = '//static.rapidonline.com/catalogueimages/product/62/30/s62-3039p01ws.jpg';

        $part = $this->details($this->productPage(jsonLd: $jsonLd));

        $this->assertSame('https://static.rapidonline.com/catalogueimages/product/62/30/s62-3039p01ws.jpg', $part->preview_image_url);
    }

    public function testJsonLdWithoutStraySemicolon(): void
    {
        $part = $this->details($this->productPage(semicolon: false));

        $this->assertSame('62-3039', $part->provider_id);
    }

    public function testUnusualJsonLdShapes(): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['@type'] = ['Product', 'Thing'];
        $jsonLd['brand'] = 'Royal Ohm';
        $jsonLd['offers'] = [$jsonLd['offers']];
        $jsonLd['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => 'List', 'value' => ['a', 'b']];
        $jsonLd['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => 'Empty', 'value' => ''];

        $part = $this->details($this->productPage(jsonLd: $jsonLd, shopData: null));

        $this->assertSame('Royal Ohm', $part->manufacturer);
        $this->assertSame(self::PRODUCT_URL, $part->provider_url);
        //The parameters with an invalid or empty value are skipped
        $this->assertCount(4, $part->parameters);
        $this->assertSame('16.37', $part->vendor_infos[0]->prices[0]->price);
    }

    public function testProductInGraph(): void
    {
        $graph = ['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebSite', 'name' => 'Rapid'], $this->jsonLdProduct()]];

        $part = $this->details($this->productPage(jsonLd: $graph));

        $this->assertSame('62-3039', $part->provider_id);
    }

    public function testProductUrlFallsBackToTheUrlOfThePage(): void
    {
        $jsonLd = $this->jsonLdProduct();
        unset($jsonLd['offers']['url']);

        $part = $this->details($this->productPage(jsonLd: $jsonLd, shopData: null));

        $this->assertSame(self::PRODUCT_URL, $part->provider_url);
        $this->assertSame(self::PRODUCT_URL, $part->vendor_infos[0]->product_url);
    }

    public function testGetDetailsRejectsDifferentProduct(): void
    {
        $jsonLd = $this->jsonLdProduct();
        $jsonLd['sku'] = '62-3426';

        $this->respondWith($this->productPage(jsonLd: $jsonLd), 'https://www.rapidonline.com/replacement-62-3426');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("different product '62-3426'");
        $this->provider->getDetails('62-3039');
    }

    public function testGetDetailsRejectsInvalidId(): void
    {
        $this->httpClient->setResponseFactory(function (): MockResponse {
            $this->fail('No request should be sent for an invalid id');
        });

        $this->expectException(\InvalidArgumentException::class);
        $this->provider->getDetails('not a valid id!');
    }

    public function testGetDetailsThrowsIfProductIsNotFound(): void
    {
        $this->httpClient->setResponseFactory(fn(): MockResponse => $this->resultListResponse());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("'99-9999'");
        $this->provider->getDetails('99-9999');
    }

    public function testGetDetailsThrowsIfPageHasNoProduct(): void
    {
        $this->respondWith($this->productPage(jsonLd: []));

        $this->expectException(\RuntimeException::class);
        $this->provider->getDetails('62-3039');
    }

    public function testRefusedRequestPausesTheProvider(): void
    {
        $requests = 0;
        $this->httpClient->setResponseFactory(function () use (&$requests): MockResponse {
            $requests++;
            return new MockResponse('', ['http_code' => 429]);
        });

        try {
            $this->provider->getDetails('62-3039');
            $this->fail('A refused request should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused the request (HTTP status 429)', $e->getMessage());
        }

        //The second lookup must not reach the website anymore
        try {
            $this->provider->getDetails('62-3039');
            $this->fail('A paused provider should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is paused until', $e->getMessage());
        }

        $this->assertSame(1, $requests);
    }

    public function testGetHandledDomains(): void
    {
        $this->assertSame(['rapidonline.com'], $this->provider->getHandledDomains());
    }

    public static function idFromUrlProvider(): \Generator
    {
        yield 'product url' => [self::PRODUCT_URL, '62-3039'];
        yield 'product url with trailing slash' => [self::PRODUCT_URL . '/', '62-3039'];
        yield 'product url with query' => [self::PRODUCT_URL . '?utm_source=x', '62-3039'];
        yield 'without www' => ['https://rapidonline.com/some-part-12-3456', '12-3456'];
        yield 'category page' => ['https://www.rapidonline.com/resistors', null];
        yield 'other domain' => ['https://www.example.com/some-part-12-3456', null];
        yield 'look-alike domain' => ['https://notrapidonline.com/some-part-12-3456', null];
        yield 'domain as subdomain of another' => ['https://www.rapidonline.com.example.com/some-part-12-3456', null];
        yield 'not a url' => ['62-3039', null];
    }

    #[DataProvider('idFromUrlProvider')]
    public function testGetIDFromURL(string $url, ?string $expected): void
    {
        $this->assertSame($expected, $this->provider->getIDFromURL($url));
    }
}
