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

use App\Validator\Constraints\FiniteNumber;
use Symfony\Component\Validator\Constraints as Assert;

readonly class MovePartStockInput
{
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Positive]
        public int $lotId,
        #[Assert\NotNull]
        #[Assert\Positive]
        public int $targetLotId,
        #[FiniteNumber]
        #[Assert\NotNull]
        #[Assert\Positive]
        public float $amount,
        public ?string $comment = null,
        /** @var string|null ISO 8601 timestamp of when the move actually happened, if not now */
        public ?string $timestamp = null,
        public bool $deleteLotIfEmpty = false,
    ) {
    }
}
