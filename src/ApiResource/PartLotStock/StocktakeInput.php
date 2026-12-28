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

namespace App\ApiResource\PartLotStock;

use App\Validator\Constraints\FiniteNumber;
use ApiPlatform\Metadata\ApiProperty;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The input of the API endpoint to perform a stocktake on a part lot.
 * @see \App\State\PartLotStockProcessor
 */
final readonly class StocktakeInput
{
    public function __construct(
        /** @var float The amount, which was actually counted. It is rounded to whole numbers for parts, which are not measured in fractional amounts. */
        #[FiniteNumber]
        #[Assert\PositiveOrZero]
        #[ApiProperty(required: true)]
        public float $amount,
        /** @var string|null A comment, which is shown in the log */
        public ?string $comment = null,
    ) {
    }
}
