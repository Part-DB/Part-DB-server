<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Services\LogSystem;

use App\Entity\Base\AbstractDBElement;
use ReflectionClass;

/**
 * Reads and writes the properties of entities directly, without calling their getters and setters. The logged data
 * contains the raw values of the properties.
 */
final class EntityFieldAccessor
{
    public static function get(AbstractDBElement $element, string $field): mixed
    {
        $reflection = new ReflectionClass($element::class);
        $property = $reflection->getProperty($field);

        return $property->getValue($element);
    }

    /**
     * @param mixed $new_value The value to set. For enums, this can also be the backing value
     */
    public static function set(AbstractDBElement $element, string $field, mixed $new_value): void
    {
        //If the field name contains a dot, it is a embeddedable object and we need to split the field name
        if (str_contains($field, '.')) {
            [$embedded, $embedded_field] = explode('.', $field);

            $elementClass = new ReflectionClass($element::class);
            $property = $elementClass->getProperty($embedded);
            $embeddedClass = $property->getValue($element);

            $embeddedReflection = new ReflectionClass($embeddedClass::class);
            $property = $embeddedReflection->getProperty($embedded_field);
            $target_element = $embeddedClass;
        } else {
            $reflection = new ReflectionClass($element::class);
            $property = $reflection->getProperty($field);
            $target_element = $element;
        }

        //Check if the property is an BackedEnum, then convert the int or float value to an enum instance
        if ((is_string($new_value) || is_int($new_value))
            && $property->getType() instanceof \ReflectionNamedType
            && is_a($property->getType()->getName(), \BackedEnum::class, true)) {
            /** @phpstan-var class-string<\BackedEnum> $enum_class */
            $enum_class = $property->getType()->getName();
            $new_value = $enum_class::from($new_value);
        }

        $property->setValue($target_element, $new_value);
    }
}
