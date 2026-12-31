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

use App\Services\InfoProviderSystem\PriceParser;
use App\Entity\Attachments\Attachment;
use App\Exceptions\ProviderIDNotSupportedException;
use App\Helpers\RandomizeUseragentHttpClient;
use App\Services\InfoProviderSystem\SubmittedPageStorage;
use App\Services\InfoProviderSystem\CreateFromUrlHelper;
use App\Services\InfoProviderSystem\DTOs\ParameterDTO;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\PriceDTO;
use App\Services\InfoProviderSystem\DTOs\ProviderInfoDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use App\Settings\InfoProviderSystem\GenericWebProviderSettings;
use Brick\Schema\Interfaces\AggregateOffer;
use Brick\Schema\Interfaces\BreadcrumbList;
use Brick\Schema\Interfaces\ImageObject;
use Brick\Schema\Interfaces\Product;
use Brick\Schema\Interfaces\PropertyValue;
use Brick\Schema\Interfaces\QuantitativeValue;
use Brick\Schema\Interfaces\Thing;
use Brick\Schema\SchemaReader;
use Brick\Schema\SchemaTypeList;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class GenericWebProvider implements InfoProviderInterface
{

    use FixAndValidateUrlTrait;

    public const DISTRIBUTOR_NAME = 'Website';
    public const PROVIDER_KEY = 'generic_web';

    private readonly HttpClientInterface $httpClient;

    public function __construct(HttpClientInterface $httpClient, private readonly GenericWebProviderSettings $settings,
        private readonly CreateFromUrlHelper $createFromUrlHelper,
        private readonly SubmittedPageStorage $browserHtmlStorage,
    )
    {
        //Use NoPrivateNetworkHttpClient to prevent SSRF vulnerabilities, and RandomizeUseragentHttpClient to make it harder for servers to block us
        $this->httpClient = (new RandomizeUseragentHttpClient(new NoPrivateNetworkHttpClient($httpClient)))->withOptions(
            [
                'timeout' => 15,
            ]
        );
    }

    public function getProviderInfo(): ProviderInfoDTO
    {
        return new ProviderInfoDTO(
            key: self::PROVIDER_KEY,
            name: 'Generic Web URL',
            description: 'Tries to extract a part from a given product webpage URL using common metadata standards like JSON-LD and OpenGraph.',
            disabledHelp: 'Enable in settings to use this provider',
            settingsClass: GenericWebProviderSettings::class,
            capabilities: [
                ProviderCapabilities::BASIC,
                ProviderCapabilities::PICTURE,
                ProviderCapabilities::PRICE,
                ProviderCapabilities::GTIN,
            ],
        );
    }

    public function isActive(): bool
    {
        return $this->settings->enabled;
    }

    public function searchByKeyword(string $keyword, array $options = []): array
    {
        $url = $this->fixAndValidateURL($keyword);

        if (!($options[self::OPTION_SKIP_DELEGATION] ?? false)) {
            //Before loading the page, try to delegate to another provider
            $delegatedPart = $this->createFromUrlHelper->delegateToOtherProvider($url, $this);
            if ($delegatedPart !== null) {
                return [$delegatedPart];
            }
        }

        try {
            $new_options = $options;
            $new_options[self::OPTION_SKIP_DELEGATION] = true; //Skip delegation for the getDetails call to prevent infinite loops
            return [
                $this->getDetails($keyword, $new_options)
            ]; } catch (ProviderIDNotSupportedException $e) {
            return [];
        }
    }

    private function extractShopName(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === false || $host === null) {
            return self::DISTRIBUTOR_NAME;
        }
        return $host;
    }

    private function breadcrumbToCategory(?BreadcrumbList $breadcrumbList): ?string
    {
        if ($breadcrumbList === null) {
            return null;
        }

        $items = $breadcrumbList->itemListElement->getValues();
        if (count($items) < 1) {
            return null;
        }

        try {
            //Build our category from the breadcrumb items
            $categories = [];
            foreach ($items as $item) {
                if (isset($item->name)) {
                    $categories[] = trim($item->name->toString());
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return implode(' -> ', $categories);
    }

    /**
     * Creates the price of a single piece. Many pages do not use the machine-readable format, but something like "1.234,56 €".
     * @return PriceDTO[] Empty, if no price could be found in the given text
     */
    private function createPrices(?string $price, ?string $currency): array
    {
        $currency = $currency !== null && trim($currency) !== '' ? strtoupper(trim($currency)) : null;
        $price = PriceParser::parse($price, $currency, commaGroupsThousands: true);

        return $price === null ? [] : [new PriceDTO(minimum_discount_amount: 1, price: $price, currency_iso_code: $currency)];
    }

    /**
     * Returns the given weight in grams, or null if it (or its unit) is unknown.
     */
    private function parseMass(QuantitativeValue $weight): ?float
    {
        //Some pages write the unit directly into the value (like "1.5 kg")
        if (!preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*([a-z]*)\s*$/i', $weight->value->toString() ?? '', $matches)) {
            return null;
        }

        $unit = $matches[2] !== '' ? $matches[2] : ($weight->unitCode->toString() ?? $weight->unitText->toString() ?? '');
        $factor = match (strtolower(trim($unit))) {
            'grm', 'g', 'gram', 'grams' => 1.0,
            'kgm', 'kg', 'kilogram', 'kilograms' => 1000.0,
            'mgm', 'mg' => 0.001,
            'lbr', 'lb', 'lbs' => 453.59237,
            'onz', 'oz' => 28.349523125,
            default => null,
        };

        return $factor === null ? null : round((float) str_replace(',', '.', $matches[1]) * $factor, 6);
    }

    private function productToPart(Product $product, string $url, Crawler $dom, ?BreadcrumbList $categoryBreadcrumb): PartDetailDTO
    {
        $notes = $product->description->toString() ?? "";
        if ($product->disambiguatingDescription !== null) {
            if (!empty($notes)) {
                $notes .= "\n\n";
            }
            $notes .= $product->disambiguatingDescription->toString();
        }


        //Extract vendor infos
        $vendor_infos = null;
        $offer = $product->offers->getFirstValue();
        if ($offer !== null) {
            $prices = [];
            if ($offer->price->toString() !== null) {
                $prices = $this->createPrices($offer->price->toString(), $offer->priceCurrency?->toString());
            } elseif ($offer instanceof AggregateOffer) { //Check for nested offers (like IKEA does it)
                $offer2 = $offer->offers->getFirstValue();
                if ($offer2 !== null && $offer2->price->toString() !== null) {
                    $prices = $this->createPrices($offer2->price->toString(), $offer2->priceCurrency?->toString());
                }
            }

            $vendor_infos = [new PurchaseInfoDTO(
                distributor_name: $this->extractShopName($url),
                order_number: $product->sku?->toString() ?? $product->identifier?->toString() ?? 'Unknown',
                prices: $prices,
                product_url: $offer->url?->toString() ?? $url,
                prices_include_vat: true,
            )];
        }

        //Extract image:
        $image = null;
        if ($product->image !== null) {
            $imageObj = $product->image->getFirstValue();
            if (is_string($imageObj)) {
                $image = $imageObj;
            } else if ($imageObj instanceof ImageObject) {
                $image = $imageObj->contentUrl?->toString() ?? $imageObj->url?->toString();
            }
        }

        //Extract parameters from additionalProperty
        $parameters = [];
        foreach ($product->additionalProperty->getValues() as $property) {
            if ($property instanceof PropertyValue) { //TODO: Handle minValue and maxValue
                if ($property->unitText->toString() !== null) {
                    $parameters[] = ParameterDTO::parseValueField(
                        name: $property->name->toString() ?? 'Unknown',
                        value: $property->value->toString() ?? '',
                        unit: $property->unitText->toString()
                    );
                } else {
                    $parameters[] = ParameterDTO::parseValueIncludingUnit(
                        name: $property->name->toString() ?? 'Unknown',
                        value: $property->value->toString() ?? ''
                    );
                }
            }
        }

        //Try to extract weight
        $mass = null;
        if (($weight = $product->weight?->getFirstValue()) instanceof QuantitativeValue) {
            $mass = $this->parseMass($weight);
        }

        return new PartDetailDTO(
            provider_key: self::PROVIDER_KEY,
            provider_id: $url,
            name: $product->name?->toString() ?? $product->alternateName?->toString() ?? $product->mpn?->toString() ?? 'Unknown Name',
            description: $this->getMetaContent($dom, 'og:description') ?? $this->getMetaContent($dom, 'description') ?? '',
            category: $this->breadcrumbToCategory($categoryBreadcrumb) ?? $product->category?->toString(),
            manufacturer: self::propertyOrString($product->manufacturer) ?? self::propertyOrString($product->brand),
            mpn: $product->mpn?->toString(),
            preview_image_url: $image,
            provider_url: $url,
            gtin: $product->gtin14?->toString() ?? $product->gtin13?->toString() ?? $product->gtin12?->toString() ?? $product->gtin8?->toString(),
            notes: $notes,
            parameters: $parameters,
            vendor_infos: $vendor_infos,
            mass: $mass,
        );
    }

    private static function propertyOrString(SchemaTypeList|Thing|string|null $value, string $property = "name"): ?string
    {
        if ($value instanceof SchemaTypeList) {
            $value = $value->getFirstValue();
        }
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        return $value->$property?->toString();
    }


    /**
     * Gets the content of a meta tag by its name or property attribute, or null if not found
     * @param  Crawler  $dom
     * @param  string  $name
     * @return string|null
     */
    private function getMetaContent(Crawler $dom, string $name): ?string
    {
        $meta = $dom->filter('meta[property="'.$name.'"]');
        if ($meta->count() > 0) {
            return $meta->attr('content');
        }

        //Try name attribute
        $meta = $dom->filter('meta[name="'.$name.'"]');
        if ($meta->count() > 0) {
            return $meta->attr('content');
        }

        return null;
    }


    /**
     * Fixes up JSON-LD script tags, which the schema reader would otherwise fail to JSON-decode:
     * - Script tags without content are removed. infineon.com seems to do this
     * - Raw control characters (like line breaks) inside string literals are escaped. eckstein-shop.de does this
     * (see issue #1595)
     * @param  string  $html
     * @return string
     */
    private static function sanitizeJsonLdScripts(string $html): string
    {
        return preg_replace_callback(
            '#(<script\b[^>]*\btype\s*=\s*(["\']?)application/ld\+json\2[^>]*>)(.*?)(</script>)#is',
            static function (array $matches): string {
                $json = $matches[3];
                if (trim($json) === '') {
                    return '';
                }

                if (!self::isValidJson($json)) {
                    $fixed = self::escapeControlCharsInJsonStrings($json);
                    if (self::isValidJson($fixed)) {
                        $json = $fixed;
                    }
                }

                return $matches[1].$json.$matches[4];
            },
            $html
        ) ?? $html;
    }

    private static function isValidJson(string $json): bool
    {
        try {
            json_decode($json, flags: JSON_THROW_ON_ERROR);
            return true;
        } catch (\JsonException) {
            return false;
        }
    }

    /**
     * Escapes raw control characters (which are not allowed in JSON) inside JSON string literals.
     * @param  string  $json
     * @return string
     */
    private static function escapeControlCharsInJsonStrings(string $json): string
    {
        return preg_replace_callback(
            '#"(?:[^"\\\\]|\\\\.)*"#s',
            static fn(array $matches): string => preg_replace_callback(
                '#[\x00-\x1F]#',
                static fn(array $char): string => match ($char[0]) {
                    "\n" => '\n',
                    "\r" => '\r',
                    "\t" => '\t',
                    default => sprintf('\u%04x', ord($char[0])),
                },
                $matches[0]
            ) ?? $matches[0],
            $json
        ) ?? $json;
    }

    public function getDetails(string $id, array $options = []): PartDetailDTO
    {
        $url = $this->fixAndValidateURL($id);

        if (!($options[self::OPTION_SKIP_DELEGATION] ?? false)) {
            //Before loading the page, try to delegate to another provider
            $delegatedPart = $this->createFromUrlHelper->delegateToOtherProviderDetails($url, $this);
            if ($delegatedPart !== null) {
                return $delegatedPart;
            }
        }

        // Use pre-fetched browser HTML if the option is set and a stored page is available for this URL
        $content = null;
        if (($token = ($options[self::OPTION_SUBMITTED_PAGE_TOKEN] ?? '')) !== '') {
            $content = $this->browserHtmlStorage->retrieve($token)?->html;
        }

        //Otherwise, fetch the page content ourselves
        if ($content === null) {
            $response = $this->httpClient->request('GET', $url);
            $content = $response->getContent();
        }

        $dom = new Crawler($content);

        //Try to determine a canonical URL
        $canonicalURL = $url;
        if ($dom->filter('link[rel="canonical"]')->count() > 0) {
            $canonicalURL = $dom->filter('link[rel="canonical"]')->attr('href');
        } else if ($dom->filter('meta[property="og:url"]')->count() > 0) {
            $canonicalURL = $dom->filter('meta[property="og:url"]')->attr('content');
        }

        //If the canonical URL is relative, make it absolute
        if (parse_url($canonicalURL, PHP_URL_SCHEME) === null) {
            $parsedUrl = parse_url($url);
            $scheme = $parsedUrl['scheme'] ?? 'https';
            $host = $parsedUrl['host'] ?? '';
            $canonicalURL = $scheme.'://'.$host.$canonicalURL;
        }

        //The page controls this value, so ignore unsafe URLs (like javascript:)
        if (!Attachment::isSafeExternalURL($canonicalURL)) {
            $canonicalURL = $url;
        }


        $schemaReader = SchemaReader::forAllFormats();
        $things = $schemaReader->readHtml(self::sanitizeJsonLdScripts($content), $canonicalURL);

        //Try to find a breadcrumb schema to extract the category
        $categoryBreadCrumbs = null;
        foreach ($things as $thing) {
            if ($thing instanceof BreadcrumbList) {
                $categoryBreadCrumbs = $thing;
                break;
            }
        }

        //Try to find a Product schema
        foreach ($things as $thing) {
            if ($thing instanceof Product) {
                return $this->productToPart($thing, $canonicalURL, $dom, $categoryBreadCrumbs);
            }
        }

        //If no JSON-LD data is found, try to extract basic data from meta tags
        $pageTitle = $dom->filter('title')->count() > 0 ? $dom->filter('title')->text() : 'Unknown';

        $prices = [];
        if ($price = $this->getMetaContent($dom, 'product:price:amount')) {
            $prices = $this->createPrices($price, $this->getMetaContent($dom, 'product:price:currency'));
        } else {
            //Amazon fallback
            $amazonAmount = $dom->filter('input[type="hidden"][name*="amount"]');
            if ($amazonAmount->count() > 0) {
                $amazonCurrency = $dom->filter('input[type="hidden"][name*="currencyCode"]');
                $prices = $this->createPrices($amazonAmount->first()->attr('value'),
                    $amazonCurrency->count() > 0 ? $amazonCurrency->first()->attr('value') : null);
            }
        }

        $vendor_infos = [new PurchaseInfoDTO(
            distributor_name: $this->extractShopName($canonicalURL),
            order_number: 'Unknown',
            prices: $prices,
            product_url: $canonicalURL,
            prices_include_vat: true,
        )];

        return new PartDetailDTO(
            provider_key: self::PROVIDER_KEY,
            provider_id: $canonicalURL,
            name: $this->getMetaContent($dom, 'og:title') ?? $pageTitle,
            description: $this->getMetaContent($dom, 'og:description') ?? $this->getMetaContent($dom, 'description') ?? '',
            manufacturer: $this->getMetaContent($dom, 'product:brand'),
            preview_image_url: $this->getMetaContent($dom, 'og:image'),
            provider_url: $canonicalURL,
            vendor_infos: $vendor_infos,
        );
    }

}
