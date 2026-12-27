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

namespace App\Services\ValueHistory;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The kinds of values whose history can be recorded for a part and shown in its value history chart.
 */
enum ValueHistoryMetric: string implements TranslatableInterface
{
    /** The stock each supplier reported (one series per orderdetail) */
    case SUPPLIER_STOCK = 'supplier_stock';
    /** The lead time each supplier reported, in days (one series per orderdetail) */
    case SUPPLIER_LEAD_TIME = 'supplier_lead_time';
    /** The unit price of each supplier at the configured quantities, in the base currency (one series per orderdetail and quantity) */
    case SUPPLIER_PRICE = 'supplier_price';
    /** The own stock of the part (the sum of all its part lots) */
    case INSTOCK = 'instock';
    /** The numeric value of the configured parameters of the part (one series per parameter name) */
    case PARAMETER = 'parameter';

    /**
     * Whether every retrieval of the value is recorded (once a day), even if it did not change. Otherwise, a value is
     * only recorded when it changes, and it is valid until the next change.
     * The stock and the lead time of the suppliers are snapshots which are only valid at the time they were retrieved,
     * so a value which was not retrieved again for some days is not shown as still valid in the chart.
     */
    public function isSampled(): bool
    {
        return match ($this) {
            self::SUPPLIER_STOCK, self::SUPPLIER_LEAD_TIME => true,
            default => false,
        };
    }

    /**
     * How the series of this metric are combined into one, when the chart does not show each supplier on its own:
     * the stock of all suppliers is added up, of the lead times and prices the best (the lowest) is shown.
     * Null if the series of this metric are never combined.
     */
    public function getAggregation(): ?string
    {
        return match ($this) {
            self::SUPPLIER_STOCK => 'sum',
            self::SUPPLIER_LEAD_TIME, self::SUPPLIER_PRICE => 'min',
            default => null,
        };
    }

    public function getTranslationKey(): string
    {
        return 'value_history.metric.'.$this->value;
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->getTranslationKey(), locale: $locale);
    }
}
