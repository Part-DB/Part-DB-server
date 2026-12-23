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

namespace App\Services\InfoProviderSystem\Providers;

use App\Entity\Parts\ManufacturingStatus;
use App\Services\InfoProviderSystem\DTOs\FileDTO;
use App\Services\InfoProviderSystem\DTOs\ParameterDTO;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\PriceDTO;
use App\Services\InfoProviderSystem\DTOs\ProviderInfoDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use App\Settings\InfoProviderSystem\RapidOnlineSettings;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\UriResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Retrieves product information from rapidonline.com (Rapid Electronics, UK).
 *
 * Rapid has no public API and renders its keyword search results client-side, so only lookups by Rapid order code
 * (e.g. "62-3039") or by exact manufacturer part number are supported: The shop redirects such a search straight
 * to the product page. The product page contains the product as schema.org JSON-LD (name, MPN, brand, specifications),
 * and as JSON for the shop's own scripts (prices, stock, discontinued flag, weight). The price table and the datasheet
 * links are read from the HTML as a fallback.
 *
 * All requests are spaced by a configurable delay (see ThrottledRequestTrait).
 */
class RapidOnlineProvider implements InfoProviderInterface, URLHandlerInfoProviderInterface
{
    use ThrottledRequestTrait;

    public const PROVIDER_KEY = 'rapidonline';

    public const BASE_URL = 'https://www.rapidonline.com';

    public const DISTRIBUTOR_NAME = 'Rapid Electronics';

    /** The format of a Rapid order code in a product URL, e.g. 62-3039 */
    private const URL_ORDER_CODE_REGEX = '\d{2}-\d{4}';

    /** The ids we accept for getDetails(): Order codes, but we do not want to depend on the exact format */
    private const ID_REGEX = '/^[A-Za-z0-9][A-Za-z0-9-]{2,20}$/';

    public function __construct(private readonly HttpClientInterface $client,
        private readonly RapidOnlineSettings $settings,
        private readonly CacheItemPoolInterface $partInfoCache,
    )
    {
    }

    public function getProviderInfo(): ProviderInfoDTO
    {
        return new ProviderInfoDTO(
            key: self::PROVIDER_KEY,
            name: 'Rapid Electronics',
            description: 'Retrieves part information from rapidonline.com. Search by Rapid order code (e.g. 62-3039) or by exact manufacturer part number.',
            url: self::BASE_URL . '/',
            disabledHelp: 'Enable the provider in provider settings',
            settingsClass: RapidOnlineSettings::class,
            capabilities: [
                ProviderCapabilities::BASIC,
                ProviderCapabilities::PICTURE,
                ProviderCapabilities::PRICE,
                ProviderCapabilities::DATASHEET,
                ProviderCapabilities::PARAMETERS,
                ProviderCapabilities::STOCK_LEVEL,
            ],
            slow: true,
        );
    }

    public function isActive(): bool
    {
        return $this->settings->enabled;
    }

    private function getRequestDelay(): int
    {
        return $this->settings->requestDelay;
    }

    /**
     * Searches for the given term in the shop. If the term is an order code or an exact MPN, the shop redirects to
     * the product page, and the content and the final URL of the page are returned. Otherwise, null is returned.
     * @return array{content: string, url: string}|null
     */
    private function fetchProductPage(string $term): ?array
    {
        $response = $this->throttledRequest('GET', self::BASE_URL . '/search', [
            'query' => ['query' => $term],
        ]);

        //If the shop did not redirect us, we got a (client side rendered) result list, which we can not use
        if ((int) $response->getInfo('redirect_count') < 1) {
            return null;
        }

        $url = (string) $response->getInfo('url');
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        if ($path === '' || $path === '/search') {
            return null;
        }

        return ['content' => $response->getContent(), 'url' => $url];
    }

    public function searchByKeyword(string $keyword, array $options = []): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        //Allow to paste a product URL
        if (preg_match('#^https?://#i', $keyword) === 1) {
            $keyword = $this->getIDFromURL($keyword);
            //Pages of the shop which are no product pages (and other websites) are not searched for
            if ($keyword === null) {
                return [];
            }
        }

        $page = $this->fetchProductPage($keyword);
        $detail = $page !== null ? $this->parseProductPage($page['content'], $page['url']) : null;

        return $detail === null ? [] : [$detail];
    }

    public function getDetails(string $id, array $options = []): PartDetailDTO
    {
        $id = trim($id);
        if (preg_match(self::ID_REGEX, $id) !== 1) {
            throw new \InvalidArgumentException("The id must be a Rapid order code (e.g. 62-3039), got '$id'!");
        }

        $page = $this->fetchProductPage($id);
        $detail = $page !== null ? $this->parseProductPage($page['content'], $page['url']) : null;
        if ($detail === null) {
            throw new \RuntimeException("Could not resolve the Rapid product page for the order code '$id'!");
        }

        //Rapid redirects replaced products to their successor, we must not return the data of another product
        if (strcasecmp($detail->provider_id, $id) !== 0) {
            throw new \RuntimeException("Rapid redirected the order code '$id' to the different product '{$detail->provider_id}'!");
        }

        return $detail;
    }

    /**
     * Builds the part from the content of a product page. Returns null if the page has no product data.
     * @param  string  $content The HTML of the page
     * @param  string  $pageUrl The (final) URL of the page
     */
    private function parseProductPage(string $content, string $pageUrl): ?PartDetailDTO
    {
        $dom = new Crawler($content);

        $product = null;
        $breadcrumbs = null;
        foreach ($this->parseJsonLd($dom) as $block) {
            if ($this->hasType($block, 'Product')) {
                $product ??= $block;
            } elseif ($this->hasType($block, 'BreadcrumbList')) {
                $breadcrumbs ??= $block;
            }
        }

        $orderCode = $product['sku'] ?? null;
        if (!is_string($orderCode) || trim($orderCode) === '' || !is_string($product['name'] ?? null)) {
            return null;
        }
        $orderCode = trim($orderCode);

        $offer = $product['offers'] ?? [];
        //Offers can be a list of offers
        if (is_array($offer) && array_is_list($offer)) {
            $offer = $offer[0] ?? [];
        }
        if (!is_array($offer)) {
            $offer = [];
        }

        //The data the shop's own scripts use. It is more reliable than parsing text, but not part of any standard
        $shopData = $this->parseShopData($content);

        $canonical = $dom->filter('link[rel="canonical"]');
        $productUrl = $this->normalizeURL(is_string($offer['url'] ?? null) ? $offer['url'] : '', $pageUrl)
            ?? $this->normalizeURL($canonical->count() > 0 ? (string) $canonical->attr('href') : '', $pageUrl)
            ?? $pageUrl;

        $currency = is_string($offer['priceCurrency'] ?? null) ? $offer['priceCurrency'] : 'GBP';
        $prices = $this->getPrices($dom, $shopData, $offer, $currency);

        //The prices are without VAT: The page shows them like this by default (the price table is labelled "Ex VAT")
        $purchaseInfo = new PurchaseInfoDTO(
            distributor_name: self::DISTRIBUTOR_NAME,
            order_number: $orderCode,
            prices: $prices,
            product_url: $productUrl,
            prices_include_vat: false,
            available_amount: isset($shopData['AvailableStock']) && is_numeric($shopData['AvailableStock']) ? (float) $shopData['AvailableStock'] : null,
        );

        $image = $product['image'] ?? null;
        $image = is_array($image) ? ($image[0] ?? null) : $image;

        $brand = $product['brand'] ?? null;
        $brand = is_array($brand) ? ($brand['name'] ?? null) : $brand;

        $mass = isset($shopData['Weight']) && is_numeric($shopData['Weight']) && $shopData['Weight'] > 0 ? (float) $shopData['Weight'] : null;

        return new PartDetailDTO(
            provider_key: self::PROVIDER_KEY,
            provider_id: $orderCode,
            name: $this->decode($product['name']),
            description: is_string($product['description'] ?? null) ? $this->decode($product['description']) : '',
            category: $this->getCategory($breadcrumbs, $product),
            manufacturer: is_string($brand) && trim($brand) !== '' ? $this->decode($brand) : null,
            mpn: is_string($product['mpn'] ?? null) ? $product['mpn'] : null,
            preview_image_url: is_string($image) ? $this->normalizeURL($image, $pageUrl) : null,
            manufacturing_status: $this->getManufacturingStatus($shopData, $offer),
            provider_url: $productUrl,
            notes: $this->getNotes($shopData),
            datasheets: $this->parseDatasheets($dom, $pageUrl),
            parameters: $this->parseParameters($product),
            vendor_infos: [$purchaseInfo],
            mass: $mass,
        );
    }

    /**
     * Returns all JSON-LD blocks of the page (also the ones nested in a @graph).
     * @return array<int, array<string, mixed>>
     */
    private function parseJsonLd(Crawler $dom): array
    {
        $blocks = [];
        $dom->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$blocks): void {
            //Rapid ends the product block with a stray semicolon, which makes the JSON invalid
            $json = rtrim(trim($node->text('', false)), "; \t\n\r");
            try {
                $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return;
            }
            if (!is_array($data)) {
                return;
            }

            if (isset($data['@graph']) && is_array($data['@graph'])) {
                foreach ($data['@graph'] as $item) {
                    if (is_array($item)) {
                        $blocks[] = $item;
                    }
                }
            } else {
                $blocks[] = $data;
            }
        });

        return $blocks;
    }

    private function hasType(array $block, string $type): bool
    {
        $types = $block['@type'] ?? [];

        return in_array($type, (array) $types, true);
    }

    /**
     * Returns the product data, which the page passes to the scripts of the shop (the "Product: {...}" line).
     * @return array<string, mixed> The data, or an empty array if it is not available
     */
    private function parseShopData(string $content): array
    {
        if (preg_match('/^\s*Product:\s*(\{.*\})\s*,?\s*$/m', $content, $matches) !== 1) {
            return [];
        }

        try {
            $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    private function getCategory(?array $breadcrumbs, array $product): ?string
    {
        $names = [];
        foreach ($breadcrumbs['itemListElement'] ?? [] as $item) {
            $name = is_array($item) && is_string($item['name'] ?? null) ? $this->decode($item['name']) : '';
            //The first element is the shop's home page
            if ($name !== '' && ($item['position'] ?? 0) > 1) {
                $names[] = $name;
            }
        }

        if ($names !== []) {
            return implode(' -> ', $names);
        }

        return is_string($product['category'] ?? null) ? $this->decode($product['category']) : null;
    }

    /**
     * The shop does not tell whether the manufacturer still makes a part, and stock does not say anything about it
     * (a part which is no longer produced can be in stock for a long time). So the only status we report is that
     * the shop itself flags the product as discontinued. The stock level is part of the supplier data.
     */
    private function getManufacturingStatus(array $shopData, array $offer): ManufacturingStatus
    {
        if (($shopData['IsDiscontinued'] ?? false) === true || ($offer['availability'] ?? null) === 'https://schema.org/Discontinued') {
            return ManufacturingStatus::DISCONTINUED;
        }

        return ManufacturingStatus::NOT_SET;
    }

    private function getNotes(array $shopData): ?string
    {
        $factor = $shopData['PieceConversionFactor'] ?? null;
        if (is_numeric($factor) && $factor > 1) {
            return sprintf('Sold as a pack of %s pieces. The prices are per pack.', rtrim(rtrim(number_format((float) $factor, 2, '.', ''), '0'), '.'));
        }

        return null;
    }

    /**
     * @return ParameterDTO[]
     */
    private function parseParameters(array $product): array
    {
        $parameters = [];
        foreach ($product['additionalProperty'] ?? [] as $property) {
            if (!is_array($property) || !is_scalar($property['name'] ?? null) || !is_scalar($property['value'] ?? null)) {
                continue;
            }
            $name = $this->decode((string) $property['name']);
            $value = $this->decode((string) $property['value']);
            if ($name === '' || $value === '') {
                continue;
            }
            $parameters[] = ParameterDTO::parseValueIncludingUnit($name, $value);
        }

        return $parameters;
    }

    /**
     * Returns the price breaks of the product. The price data of the shop's scripts is preferred, followed by the
     * price table and the single price of the JSON-LD.
     * @return PriceDTO[]
     */
    private function getPrices(Crawler $dom, array $shopData, array $offer, string $currency): array
    {
        //Products with a price on application have no prices at all
        if (($shopData['PriceOnApplication'] ?? false) === true) {
            return [];
        }

        $prices = [];
        foreach ($shopData['Prices'] ?? [] as $price) {
            if (!is_array($price) || !is_numeric($price['Quantity'] ?? null) || !is_numeric($price['UnitPrice'] ?? null)
                || $price['Quantity'] <= 0 || $price['UnitPrice'] <= 0) {
                continue;
            }
            $prices[] = new PriceDTO(minimum_discount_amount: (float) $price['Quantity'],
                price: $this->formatPrice((float) $price['UnitPrice']), currency_iso_code: $currency, includes_tax: false);
        }
        if ($prices !== []) {
            return $prices;
        }

        $prices = $this->parsePriceTable($dom);
        if ($prices !== []) {
            return $prices;
        }

        //The last resort is the single price of the JSON-LD (but a price of 0 is not a price)
        if (is_numeric($offer['price'] ?? null) && $offer['price'] > 0) {
            return [new PriceDTO(minimum_discount_amount: 1.0, price: $this->formatPrice((float) $offer['price']),
                currency_iso_code: $currency, includes_tax: false)];
        }

        return [];
    }

    /**
     * Reads the price table of the page ("1+", "£16.37"). Rows which can not be read are ignored.
     * @return PriceDTO[]
     */
    private function parsePriceTable(Crawler $dom): array
    {
        $prices = [];
        $dom->filter('table.largePriceTable tr')->each(function (Crawler $row) use (&$prices): void {
            $cells = $row->filter('td');
            if ($cells->count() < 2) {
                return;
            }

            //Non-breaking spaces are part of the texts, and the quantity can have a thousands separator ("1,000+")
            $quantityText = str_replace(["\u{00A0}", ',', ' '], '', $cells->eq(0)->text(''));
            //A price in promotion is shown with the old price, the current price is the last one
            $priceText = str_replace("\u{00A0}", ' ', $cells->eq(1)->text(''));

            if (preg_match('/^(\d+)\+?$/', $quantityText, $q) !== 1
                || preg_match_all('/([£€$])\s*(\d[\d,]*(?:\.\d+)?)/u', $priceText, $p, PREG_SET_ORDER) < 1) {
                return;
            }
            $last = end($p);

            $currency = match ($last[1]) {
                '€' => 'EUR',
                '$' => 'USD',
                default => 'GBP',
            };

            $prices[] = new PriceDTO(minimum_discount_amount: (float) $q[1],
                price: str_replace(',', '', $last[2]), currency_iso_code: $currency, includes_tax: false);
        });

        return $prices;
    }

    /**
     * Formats a price without exponent and without trailing zeros.
     */
    private function formatPrice(float $price): string
    {
        return rtrim(rtrim(number_format($price, 6, '.', ''), '0'), '.');
    }

    /**
     * @return FileDTO[]
     */
    private function parseDatasheets(Crawler $dom, string $pageUrl): array
    {
        $files = [];
        $dom->filter('#dataSheets a.dataSheetItem')->each(function (Crawler $node) use (&$files, $pageUrl): void {
            $href = $this->normalizeURL((string) $node->attr('href'), $pageUrl);
            if ($href === null) {
                return;
            }

            $name = trim($node->filter('label')->count() > 0 ? $node->filter('label')->text('') : '');
            $files[$href] = new FileDTO($href, $name !== '' ? $name : null);
        });

        return array_values($files);
    }

    /**
     * Makes the given URL absolute (Rapid uses protocol relative links), and returns null for URLs which are empty
     * or which are no http(s) URLs.
     */
    private function normalizeURL(string $url, string $baseUrl): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        try {
            $url = UriResolver::resolve($url, $baseUrl);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : null;
    }

    private function decode(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function getHandledDomains(): array
    {
        return ['rapidonline.com'];
    }

    public function getIDFromURL(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || preg_match('/(^|\.)rapidonline\.com$/i', $host) !== 1) {
            return null;
        }

        //Product URLs look like /100r-0-25w-royal-ohm-metal-film-resistor-box-of-1000-62-3039
        if (preg_match('/-(' . self::URL_ORDER_CODE_REGEX . ')\/?$/', (string) parse_url($url, PHP_URL_PATH), $m) === 1) {
            return $m[1];
        }

        return null;
    }
}
