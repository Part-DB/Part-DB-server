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
use App\Entity\Parts\PartLot;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The input of the API endpoint to move stock from a part lot to another one.
 * @see \App\State\PartLotStockProcessor
 */
final class MoveStockInput
{
    /**
     * @var PartLot|null The part lot to move the stock to. It must belong to the same part.
     */
    //Not part of the constructor, as an IRI of another type of element would cause a server error there
    #[ApiProperty(readableLink: false, writableLink: false, required: true)]
    #[Assert\NotNull]
    public ?PartLot $target = null;

    public function __construct(
        /** @var float The amount to move. It is rounded to whole numbers for parts, which are not measured in fractional amounts. */
        #[FiniteNumber]
        #[Assert\Positive]
        #[ApiProperty(required: true)]
        public readonly float $amount,
        /** @var string|null A comment, which is shown in the log */
        public readonly ?string $comment = null,
    ) {
    }
}
