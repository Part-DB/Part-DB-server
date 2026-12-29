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
 * A single association to another part (e.g. "is a replacement for"), nested inside create_part/update_part as
 * `associatedPartsAsOwner`. A present `id` targets an existing association (belonging to the same part); an
 * absent `id` creates a new one. `type` is the name of an App\Entity\Parts\AssociationType enum case
 * (e.g. "COMPATIBLE", "SUPERSEDES", "OTHER").
 */
final readonly class AssociatedPartInput
{
    use NestedItemInputTrait;

    /**
     * @param int|null $id The ID of an existing item to update. Fields which are not given stay unchanged. Omit it to create a new item.
     * @param int|null $otherPartId The ID of the other part. Required for new associations.
     * @param string|null $type One of OTHER, COMPATIBLE, SUPERSEDES. Defaults to OTHER.
     * @param string|null $otherType A description of the type, if type is OTHER. Pass null to clear.
     * @param string|null $comment Pass null to clear.
     * @param array<string, bool> $providedFields Which keys were actually present in the raw MCP arguments
     */
    public function __construct(
        public ?int $id,
        public ?int $otherPartId,
        public ?string $type,
        public ?string $otherType,
        public ?string $comment,
        private array $providedFields = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: PartInputHelpers::int($data, 'id'),
            otherPartId: PartInputHelpers::int($data, 'otherPartId'),
            type: PartInputHelpers::str($data, 'type'),
            otherType: PartInputHelpers::str($data, 'otherType'),
            comment: PartInputHelpers::str($data, 'comment'),
            providedFields: array_fill_keys(array_keys($data), true),
        );
    }
}
