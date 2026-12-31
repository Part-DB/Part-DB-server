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


namespace App\ApiPlatform;

use Symfony\Component\Serializer\NameConverter\NameConverterInterface;

/**
 * The properties of orderdetails which have another name in the API than in the entity (see the SerializedName attributes there).
 * The filter for selecting the returned properties needs it, as it does not know the class the names belong to.
 */
final class OrderdetailPropertyNameConverter implements NameConverterInterface
{
    private const API_NAMES = [
        'supplierpartnr' => 'supplier_part_number',
        'prices_includes_vat' => 'prices_include_vat',
    ];

    public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
    {
        return self::API_NAMES[$propertyName] ?? $propertyName;
    }

    public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
    {
        $name = array_search($propertyName, self::API_NAMES, true);

        return $name === false ? $propertyName : $name;
    }
}
