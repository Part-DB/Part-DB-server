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
use Symfony\Component\Translation\TranslatableMessage;

readonly class GTINBarcodeScanResult implements BarcodeScanResultInterface
{
    public function __construct(
        public string $gtin,
    ) {
    }

    public function getDecodedForInfoMode(): array
    {
        $decoded = [
            'GTIN' => $this->gtin,
            'GTIN type' => GTIN::getType($this->gtin) ?? 'Invalid GTIN',
            'Valid' => GTIN::isValid($this->gtin) ? 'Yes' : 'No',
        ];

        $kind = GTIN::getKind($this->gtin);
        if ($kind !== null) {
            $decoded['label_scanner.gtin.kind'] = new TranslatableMessage('label_scanner.gtin.kind.'.$kind);
        }

        $packaging = GTIN::getPackaging($this->gtin);
        if ($packaging !== null) {
            $decoded['label_scanner.gtin.packaging'] = new TranslatableMessage('label_scanner.gtin.packaging.'.$packaging);
        }

        $contained = GTIN::getContainedGTIN($this->gtin);
        if ($contained !== null) {
            $decoded['label_scanner.gtin.contained'] = $contained;
        }

        return $decoded;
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
