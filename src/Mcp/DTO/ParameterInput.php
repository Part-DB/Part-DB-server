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

namespace App\Mcp\DTO;

/**
 * A single part parameter (e.g. "Voltage: 5V typ."), nested inside create_part/update_part. A present `id`
 * targets an existing parameter (belonging to the same part); an absent `id` creates a new one.
 */
final readonly class ParameterInput
{
    use NestedItemInputTrait;

    /**
     * @param int|null $id The ID of an existing item to update. Fields which are not given stay unchanged. Omit it to create a new item.
     * @param string|null $name The name of the parameter (e.g. "Resistance"). Required for new parameters.
     * @param string|null $group Pass null to clear.
     * @param string|null $symbol The symbol of the parameter (e.g. "R"). Pass null to clear.
     * @param float|null $valueMin Pass null to clear.
     * @param float|null $valueTypical Pass null to clear.
     * @param float|null $valueMax Pass null to clear.
     * @param string|null $unit The unit of the values (e.g. "V"). Pass null to clear.
     * @param string|null $valueText A value given as text. Pass null to clear.
     * @param array<string, bool> $providedFields Which keys were actually present in the raw MCP arguments
     */
    public function __construct(
        public ?int $id,
        public ?string $name,
        public ?string $group,
        public ?string $symbol,
        public ?float $valueMin,
        public ?float $valueTypical,
        public ?float $valueMax,
        public ?string $unit,
        public ?string $valueText,
        private array $providedFields = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: PartInputHelpers::int($data, 'id'),
            name: PartInputHelpers::str($data, 'name'),
            group: PartInputHelpers::str($data, 'group'),
            symbol: PartInputHelpers::str($data, 'symbol'),
            valueMin: PartInputHelpers::float($data, 'valueMin'),
            valueTypical: PartInputHelpers::float($data, 'valueTypical'),
            valueMax: PartInputHelpers::float($data, 'valueMax'),
            unit: PartInputHelpers::str($data, 'unit'),
            valueText: PartInputHelpers::str($data, 'valueText'),
            providedFields: array_fill_keys(array_keys($data), true),
        );
    }
}
