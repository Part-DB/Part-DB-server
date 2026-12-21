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

/**
 * One value of a part, as it is recorded in the value history.
 */
final readonly class ValueHistorySample
{
    /**
     * @param  ValueHistoryMetric  $metric  The kind of the value
     * @param  string  $series  Identifies the series of the value within the metric of the part, e.g. the orderdetail
     * @param  string  $label  The name of the series shown in the chart, e.g. the supplier
     * @param  float|null  $value  The value, null if it is not known (anymore)
     * @param  string  $unit  The unit of the value, e.g. the currency of a price
     * @param  \DateTimeImmutable|null  $observed_at  When the value was retrieved, if it was not retrieved right now
     */
    public function __construct(
        public ValueHistoryMetric $metric,
        public string $series,
        public string $label,
        public ?float $value,
        public string $unit = '',
        public ?\DateTimeImmutable $observed_at = null,
    ) {
    }
}
