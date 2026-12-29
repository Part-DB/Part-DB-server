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
 * A single supplier order detail, nested inside create_part/update_part. A present `id` targets an existing
 * orderdetail (belonging to the same part); an absent `id` creates a new one.
 */
final readonly class OrderdetailInput
{
    use NestedItemInputTrait;

    /**
     * @param int|null $id The ID of an existing item to update. Fields which are not given stay unchanged. Omit it to create a new item.
     * @param int|null $supplierId Required for new orderdetails.
     * @param string|null $supplierPartNr The order number of the supplier. Pass null to clear.
     * @param bool|null $obsolete Pass null to reset to false.
     * @param string|null $supplierProductUrl Pass null to clear.
     * @param bool|null $pricesIncludesVat Pass null if it is unknown.
     * @param PricedetailInput[] $pricedetails The price breaks. If omitted, the existing ones stay unchanged. Otherwise, existing ones which are not contained are removed.
     * @param array<string, bool> $providedFields Which keys were actually present in the raw MCP arguments
     */
    public function __construct(
        public ?int $id,
        public ?int $supplierId,
        public ?string $supplierPartNr,
        public ?bool $obsolete,
        public ?string $supplierProductUrl,
        public ?bool $pricesIncludesVat,
        public array $pricedetails,
        private array $providedFields = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: PartInputHelpers::int($data, 'id'),
            supplierId: PartInputHelpers::int($data, 'supplierId'),
            supplierPartNr: PartInputHelpers::str($data, 'supplierPartNr'),
            obsolete: PartInputHelpers::bool($data, 'obsolete'),
            supplierProductUrl: PartInputHelpers::str($data, 'supplierProductUrl'),
            pricesIncludesVat: PartInputHelpers::bool($data, 'pricesIncludesVat'),
            pricedetails: array_map(PricedetailInput::fromArray(...), PartInputHelpers::arr($data, 'pricedetails')),
            providedFields: array_fill_keys(array_keys($data), true),
        );
    }
}
