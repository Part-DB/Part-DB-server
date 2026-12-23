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


namespace App\Services\LabelSystem\BarcodeScanner;

use App\Helpers\GTIN;

readonly class GTINBarcodeScanResult implements BarcodeScanResultInterface
{
    public function __construct(
        public string $gtin,
    ) {
    }

    public function getDecodedForInfoMode(): array
    {
        return [
            'GTIN' => $this->gtin,
            'GTIN type' => GTIN::getType($this->gtin) ?? 'Invalid GTIN',
            'Valid' => GTIN::isValid($this->gtin) ? 'Yes' : 'No',
        ];
    }

    /**
     * Checks if the given input is a valid GTIN. This is used to determine whether a scanned barcode should be interpreted as a GTIN or not.
     * @param  string  $input
     * @return bool
     */
    public static function isValidGTIN(string $input): bool
    {
        return GTIN::isValid($input);
    }
}
