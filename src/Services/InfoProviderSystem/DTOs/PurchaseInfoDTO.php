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


namespace App\Services\InfoProviderSystem\DTOs;

use App\Entity\Attachments\Attachment;

/**
 * This DTO represents a purchase information for a part (supplier name, order number and prices).
 * @see \App\Tests\Services\InfoProviderSystem\DTOs\PurchaseInfoDTOTest
 */
readonly class PurchaseInfoDTO
{
    /** @var bool|null If the prices contain VAT or not. Null if state is unknown. */
    public ?bool $prices_include_vat;

    /** @var string|null An url to the product page of the vendor */
    public ?string $product_url;

    public function __construct(
        public string $distributor_name,
        public string $order_number,
        /** @var PriceDTO[] */
        public array $prices,
        /** @var string|null An url to the product page of the vendor */
        ?string $product_url = null,
        ?bool $prices_include_vat = null,
        /** @var float|null The amount the distributor currently has in stock. Null means that the stock is unknown,
         * which is something different than a stock of 0. */
        public ?float $available_amount = null,
        /** @var int|null The lead time of the part in days, as reported by the distributor (usually the factory lead
         * time, which applies when the stock is not sufficient). Null means that the lead time is unknown. */
        public ?int $lead_time_days = null,
    )
    {
        //The URL comes from external sources, so drop unsafe ones (like javascript:)
        $product_url = $product_url === null ? null : trim($product_url);
        $this->product_url = $product_url !== null && Attachment::isSafeExternalURL($product_url) ? $product_url : null;

        //Ensure that the prices are PriceDTO instances
        foreach ($this->prices as $price) {
            if (!$price instanceof PriceDTO) {
                throw new \InvalidArgumentException('The prices array must only contain PriceDTO instances');
            }
        }

        //If no prices_include_vat information is given, try to deduct it from the prices
        if ($prices_include_vat === null) {
            $vatValues = array_unique(array_map(static fn(PriceDTO $price) => $price->includes_tax, $this->prices));
            if (count($vatValues) === 1) {
                $this->prices_include_vat = $vatValues[0]; //Use the value of the prices if they are all the same
            } else {
                $this->prices_include_vat = null; //If there are different values for the prices, we cannot determine if the prices include VAT or not
            }
        } else {
            $this->prices_include_vat = $prices_include_vat;
        }
    }
}
