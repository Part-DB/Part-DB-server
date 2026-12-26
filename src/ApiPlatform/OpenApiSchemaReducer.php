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

namespace App\ApiPlatform;

use ApiPlatform\OpenApi\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Removes redundant schemas from the OpenAPI documentation, without changing the documented data.
 *
 * API Platform creates an own schema for every place, where an entity is nested in another one (see
 * ResourceDefinitionNameFactory), but most of them are identical (e.g. an attachment looks the same in a category and in a
 * footprint). They are merged here, and schemas which are not used by any endpoint are removed.
 * @see \App\Tests\ApiPlatform\OpenApiSchemaReducerTest
 */
#[AsDecorator('api_platform.openapi.normalizer')]
final readonly class OpenApiSchemaReducer implements NormalizerInterface
{
    private const REF_PREFIX = '#/components/schemas/';

    public function __construct(private NormalizerInterface $decorated)
    {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        return self::reduce((array) $this->decorated->normalize($data, $format, $context));
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof OpenApi && $this->decorated->supportsNormalization($data, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return $this->decorated->getSupportedTypes($format);
    }

    /**
     * @param array<string, mixed> $openApi The normalized OpenAPI documentation
     * @return array<string, mixed>
     */
    public static function reduce(array $openApi): array
    {
        if (!is_array($openApi['components']['schemas'] ?? null)) {
            return $openApi;
        }

        $openApi = self::removeUnused($openApi);
        $shared = [];

        //Schemas, which only differ in the names of the schemas they refer to, get identical once these are merged
        while (($replacements = self::findDuplicates($openApi['components']['schemas'])) !== []) {
            $openApi['components']['schemas'] = array_diff_key($openApi['components']['schemas'], $replacements);
            $openApi = self::replaceReferences($openApi, $replacements);
            $shared += array_fill_keys($replacements, true);
        }

        return self::renameSharedSchemas($openApi, array_keys($shared));
    }

    /**
     * The names of nested schemas contain the entity they are nested in (e.g. "Attachment-Read.in-Part"). This is misleading
     * if the schema is used by multiple entities, so these are called "Attachment-Read.nested" instead.
     * @param array<string, mixed> $openApi
     * @param string[] $shared The names of the schemas, which other schemas were merged into
     * @return array<string, mixed>
     */
    private static function renameSharedSchemas(array $openApi, array $shared): array
    {
        $names = [];
        foreach ($shared as $name) {
            if (str_contains($name, '.in-') && isset($openApi['components']['schemas'][$name])) {
                $names[$name] = preg_replace('/\.in-[^.]+/', '.nested', $name);
            }
        }

        //If there are multiple different shared schemas, they need the name of the entity to be distinguishable
        $counts = array_count_values($names);
        $names = array_filter($names, static fn(string $new): bool => $counts[$new] === 1 && !isset($openApi['components']['schemas'][$new]));

        $schemas = [];
        foreach ($openApi['components']['schemas'] as $name => $schema) {
            $schemas[$names[$name] ?? $name] = $schema;
        }
        $openApi['components']['schemas'] = $schemas;

        return self::replaceReferences($openApi, $names);
    }

    /**
     * Finds identical schemas of the same entity and format.
     * @param array<string, mixed> $schemas
     * @return array<string, string> The names of the redundant schemas, and the name of the schema to use instead
     */
    private static function findDuplicates(array $schemas): array
    {
        $groups = [];
        foreach ($schemas as $name => $schema) {
            //The names look like "Category.jsonld-Read.in-Part". Schemas of different entities are never merged, as the
            //name of the entity would be misleading then
            preg_match('/^[^.-]+(\.jsonld(?![a-z]))?/i', $name, $matches);
            $groups[($matches[0] ?? $name).' '.json_encode($schema, JSON_THROW_ON_ERROR)][] = $name;
        }

        $replacements = [];
        foreach ($groups as $names) {
            //Prefer the name of the entity's own endpoints over the ones of nested schemas, and then the shortest one
            usort($names, static fn(string $a, string $b): int
                => [str_contains($a, '.in-'), strlen($a), $a] <=> [str_contains($b, '.in-'), strlen($b), $b]);
            $kept = array_shift($names);
            foreach ($names as $name) {
                $replacements[$name] = $kept;
            }
        }

        return $replacements;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, string> $replacements
     * @return array<mixed>
     */
    private static function replaceReferences(array $data, array $replacements): array
    {
        //Besides $ref, also the mapping of a discriminator refers to schemas, so check all values
        array_walk_recursive($data, static function (mixed &$value) use ($replacements): void {
            $name = self::getReferencedSchema($value);
            if ($name !== null && isset($replacements[$name])) {
                $value = self::REF_PREFIX.$replacements[$name];
            }
        });

        return $data;
    }

    /**
     * @param array<string, mixed> $openApi
     * @return array<string, mixed>
     */
    private static function removeUnused(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'];
        unset($openApi['components']['schemas']);

        $used = [];
        $pending = [$openApi];
        while ($pending !== []) {
            $current = array_pop($pending);
            array_walk_recursive($current, static function (mixed $value) use ($schemas, &$used, &$pending): void {
                $name = self::getReferencedSchema($value);
                if ($name !== null && isset($schemas[$name]) && !isset($used[$name])) {
                    $used[$name] = true;
                    $pending[] = (array) $schemas[$name];
                }
            });
        }

        $openApi['components']['schemas'] = array_intersect_key($schemas, $used);

        return $openApi;
    }

    private static function getReferencedSchema(mixed $value): ?string
    {
        return is_string($value) && str_starts_with($value, self::REF_PREFIX) ? substr($value, strlen(self::REF_PREFIX)) : null;
    }
}
