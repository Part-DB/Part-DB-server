<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

declare(strict_types=1);

namespace App\Tests\API;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Compares the real responses of all GET endpoints with the schemas in the OpenAPI documentation.
 */
final class APIResponseSchemaTest extends AuthenticatedApiTestCase
{
    /** Endpoints, which need additional parameters or do not return JSON */
    private const IGNORED_PATHS = '~info_provider|thumbnail|kicad~i';

    /** Endpoints which must have been compared, so that this test does not pass just because there are no elements */
    private const REQUIRED_PATHS = ['/api/attachments', '/api/attachments/{id}', '/api/currencies', '/api/orderdetails', '/api/parts',
        '/api/parts/{id}', '/api/pricedetails', '/api/project_bom_entries', '/api/users/{id}'];

    private array $schemas = [];

    /** @var array<string, true> */
    private array $errors = [];

    public function testResponsesMatchTheDocumentation(): void
    {
        $client = self::createAuthenticatedClient();
        foreach ([
            '/api/attachments' => ['name' => 'External', 'url' => 'https://example.com/a.pdf', 'element' => '/api/parts/1', 'attachment_type' => '/api/attachment_types/1', '_type' => 'Part'],
            '/api/currencies' => ['name' => 'Krona', 'iso_code' => 'ISK', 'exchange_rate' => '0.5'],
            '/api/pricedetails' => ['price' => '2.5', 'orderdetail' => '/api/orderdetails/1', 'min_discount_quantity' => 77, 'price_related_quantity' => 1],
            '/api/project_bom_entries' => ['project' => '/api/projects/1', 'name' => 'Entry', 'quantity' => 2, 'price' => '1.5'],
        ] as $path => $data) {
            $client->request('POST', $path, ['json' => $data]);
            self::assertResponseStatusCodeSame(201);
        }

        $normalizer = self::getContainer()->get('api_platform.openapi.normalizer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);
        $docs = $normalizer->normalize(self::getContainer()->get(OpenApiFactoryInterface::class)(), 'json');
        $this->schemas = $docs['components']['schemas'];

        $compared = [];
        foreach ($docs['paths'] as $path => $operations) {
            $schema = $operations['get']['responses']['200']['content']['application/json']['schema'] ?? null;
            if ($schema === null || preg_match(self::IGNORED_PATHS, $path)) {
                continue;
            }

            $response = $client->request('GET', preg_replace('/\{\w+\}/', '1', $path), ['headers' => ['Accept' => 'application/json']]);
            //There is not an element with the ID 1 for every type
            if ($response->getStatusCode() === 404) {
                continue;
            }
            self::assertSame(200, $response->getStatusCode(), $path);

            $data = $response->toArray();
            $this->compare($data, $schema, $path);
            if ($data !== []) {
                $compared[] = $path;
            }
        }

        self::assertSame([], array_keys($this->errors));
        self::assertSame([], array_diff(self::REQUIRED_PATHS, $compared));
    }

    private function compare(mixed $value, array $schema, string $path): void
    {
        if (isset($schema['$ref'])) {
            $schema = $this->schemas[basename((string) $schema['$ref'])];
        }

        //The value has to match one of the alternatives
        if (isset($schema['anyOf']) || isset($schema['oneOf'])) {
            $before = $this->errors;
            $best = null;
            foreach ($schema['anyOf'] ?? $schema['oneOf'] as $alternative) {
                $this->errors = [];
                $this->compare($value, $alternative, $path);
                $best = $best === null || count($this->errors) < count($best) ? $this->errors : $best;
            }
            $this->errors = $before + ($best ?? []);
            return;
        }

        $types = (array) ($schema['type'] ?? []);
        $actual = match (true) {
            $value === null => ['null'],
            is_bool($value) => ['boolean'],
            is_int($value) => ['integer', 'number'],
            is_float($value) => ['number'],
            is_string($value) => ['string'],
            $value === [] => ['array', 'object'],
            default => [array_is_list($value) ? 'array' : 'object'],
        };
        if ($types !== [] && array_intersect($actual, $types) === []) {
            $this->errors[sprintf('%s is %s, but documented as %s', $path, $actual[0], implode('|', $types))] = true;
            return;
        }

        if (!is_array($value) || isset($schema['additionalProperties'])) {
            return;
        }

        if (array_is_list($value)) {
            foreach ($value as $item) {
                $this->compare($item, $schema['items'] ?? [], $path.'[]');
            }
            return;
        }

        foreach ($value as $name => $item) {
            if (isset($schema['properties'][$name])) {
                $this->compare($item, $schema['properties'][$name], $path.'.'.$name);
            } elseif ($name !== '_type') {
                $this->errors[$path.'.'.$name.' is not documented'] = true;
            }
        }
    }
}
