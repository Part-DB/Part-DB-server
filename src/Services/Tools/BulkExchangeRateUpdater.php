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

namespace App\Services\Tools;

use App\Entity\PriceInformations\Currency;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Updates the exchange rates of multiple currencies and saves them to the database.
 */
final readonly class BulkExchangeRateUpdater
{
    public function __construct(private ExchangeRateUpdater $exchangeRateUpdater, private EntityManagerInterface $entityManager)
    {
    }

    /**
     * A failing currency does not prevent the update of the others.
     * @param  Currency[]  $currencies
     * @return array<string, \Exception> The errors of the currencies that could not be updated, indexed by their ISO code
     */
    public function update(array $currencies): array
    {
        $errors = [];

        foreach ($currencies as $currency) {
            try {
                $this->exchangeRateUpdater->update($currency);
            } catch (\Exception $exception) {
                $errors[$currency->getIsoCode()] = $exception;
            }
        }

        $this->entityManager->flush();

        return $errors;
    }
}
