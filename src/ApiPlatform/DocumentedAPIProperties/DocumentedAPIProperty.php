<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\ApiPlatform\DocumentedAPIProperties;

use ApiPlatform\Metadata\ApiProperty;

/**
 * When this attribute is applied to a class, an property will be added to the API documentation using the given parameters.
 * This is useful for adding properties to the API documentation, that are not existing in the entity class itself,
 * but get added by a normalizer.
 */
#[\Attribute(\Attribute::TARGET_CLASS| \Attribute::IS_REPEATABLE)]
final readonly class DocumentedAPIProperty
{
    public function __construct(
        /**
         * @param string $schemaName The name of the schema to add the property to (e.g. "Part-Read")
         */
        public string $schemaName,
        /**
         * @var string $property The name of the property to add to the schema
         */
        public string $property,
        public string $type = 'string',
        public bool $nullable = true,
        /**
         * @var string $description The description of the property
         */
        public ?string $description = null,
        /**
         * @var bool True if the property is readable, false otherwise
         */
        public bool $readable = true,
        /**
         * @var bool True if the property is writable, false otherwise
         */
        public bool $writeable = false,
        /**
         * @var string|null The deprecation reason of the property
         */
        public ?string $deprecationReason = null,
        /** @var mixed The default value of this property */
        public mixed $default = null,
        public mixed $example = null,
    )
    {
    }

    /**
     * Returns the attributes of the given class and its parents, as nested elements can have the type of a subclass
     * (e.g. PartAttachment), while the attributes are defined on the base class.
     * @param class-string $class
     * @return self[]
     */
    public static function getForClass(string $class): array
    {
        $result = [];
        for ($reflection = new \ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getAttributes(self::class) as $attribute) {
                $instance = $attribute->newInstance();
                $result[$instance->property] ??= $instance;
            }
        }

        return array_values($result);
    }

    public function toAPIProperty(bool $use_swagger = false): ApiProperty
    {
        $openApiContext = [];

        if (false === $this->writeable) {
            $openApiContext['readOnly'] = true;
        }
        if (!$use_swagger && false === $this->readable) {
            $openApiContext['writeOnly'] = true;
        }
        if (null !== $description = $this->description) {
            $openApiContext['description'] = $description;
        }

        $deprecationReason = $this->deprecationReason;

        // see https://github.com/json-schema-org/json-schema-spec/pull/737
        if (!$use_swagger && null !== $deprecationReason) {
            $openApiContext['deprecated'] = true;
        }

        if (!empty($default = $this->default)) {
            if ($default instanceof \BackedEnum) {
                $default = $default->value;
            }
            $openApiContext['default'] = $default;
        }

        if (!empty($example = $this->example)) {
            $openApiContext['example'] = $example;
        }

        if (!isset($openApiContext['example']) && isset($openApiContext['default'])) {
            $openApiContext['example'] = $openApiContext['default'];
        }

        $openApiContext['type'] = $this->nullable ? [$this->type, 'null'] : $this->type;

        return new ApiProperty(
            description: $this->description,
            readable: $this->readable,
            writable: $this->writeable,
            openapiContext: $openApiContext,
            types: $this->type,
            property: $this->property
        );
    }
}
