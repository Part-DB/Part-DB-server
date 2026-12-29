<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Services\LabelSystem\BarcodeScanner;

use App\Helpers\GTIN;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * @see \App\Tests\Services\LabelSystem\Barcodes\BarcodeScanHelperTest
 */
final class BarcodeScanHelper
{
    private const PREFIX_TYPE_MAP = [
        'L' => LabelSupportedElement::PART_LOT,
        'P' => LabelSupportedElement::PART,
        'S' => LabelSupportedElement::STORELOCATION,
    ];

    public const QR_TYPE_MAP = [
        'lot' => LabelSupportedElement::PART_LOT,
        'part' => LabelSupportedElement::PART,
        'location' => LabelSupportedElement::STORELOCATION,
    ];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Parse the given barcode content and return the target type and ID.
     * If the barcode could not be parsed, an exception is thrown.
     * Using the $type parameter, you can specify how the barcode should be parsed. If set to null, the function
     * will try to guess the type.
     * @param  string  $input
     * @param BarcodeSourceType|null  $type
     * @return BarcodeScanResultInterface
     */
    public function scanBarcodeContent(string $input, ?BarcodeSourceType $type = null): BarcodeScanResultInterface
    {
        //Depending on the scanner, there can be whitespace or a line break around the content
        $trimmed = trim($input);

        //Do specific parsing
        if ($type === BarcodeSourceType::INTERNAL) {
            return $this->parseInternalBarcode($input) ?? throw new InvalidArgumentException('Could not parse barcode');
        }
        if ($type === BarcodeSourceType::USER_DEFINED) {
            return $this->parseUserDefinedBarcode($input) ?? throw new InvalidArgumentException('Could not parse barcode');
        }
        if ($type === BarcodeSourceType::IPN) {
            return $this->parseIPNBarcode($input) ?? throw new InvalidArgumentException('Could not parse barcode');
        }
        if ($type === BarcodeSourceType::EIGP114) {
            return $this->parseEIGP114Barcode($input);
        }

        if ($type === BarcodeSourceType::GTIN) {
            return $this->parseGTINBarcode($trimmed);
        }

        if ($type === BarcodeSourceType::LCSC) {
	        return $this->parseLCSCBarcode($input);
	    }

        if ($type === BarcodeSourceType::AMAZON) {
            return new AmazonBarcodeScanResult($trimmed);
        }

        if ($type === BarcodeSourceType::TME) {
            return TMEBarcodeScanResult::parse($input);
        }

        //Null means auto and we try the different formats
        $internal = $this->parseInternalBarcode($input);

        //The URLs of our QR codes are unambiguous
        if ($internal !== null && str_contains($input, '://')) {
            return $internal;
        }

        //Try to parse as User defined barcode
        $result = $this->parseUserDefinedBarcode($input);
        if ($result !== null) {
            return $result;
        }

        //The other internal formats (like P1234 or 0000123) can also be the IPN or GTIN of a part. If there is such a
        //part, it is meant, as the ID is only a guess.
        if ($internal !== null) {
            $existing = $this->parseIPNBarcode($input) ?? $this->parseExistingGTINBarcode($trimmed);
            if ($existing !== null) {
                return $existing;
            }

            //The old EAN8 part labels are zero-padded IDs. So a valid GTIN-8 without leading zeros is most likely a real one,
            //if there is no part with this ID
            if (GTINBarcodeScanResult::isValidGTIN($trimmed) && !str_starts_with($trimmed, '0')
                && $this->entityManager->getRepository(Part::class)->count(['id' => $internal->target_id]) === 0) {
                return $this->parseGTINBarcode($trimmed);
            }

            return $internal;
        }

        //If the barcode is formatted as EIGP114, we can parse it directly
        if (EIGP114BarcodeScanResult::isFormat06Code($input)) {
            return $this->parseEIGP114Barcode($input);
        }

        //Try to parse as IPN barcode
        $result = $this->parseIPNBarcode($input);
        if ($result !== null) {
            return $result;
        }

        //If the result is a valid GTIN barcode, we can parse it directly
        if (GTINBarcodeScanResult::isValidGTIN($trimmed)) {
            return $this->parseGTINBarcode($trimmed);
        }

        // Try LCSC barcode
        if (LCSCBarcodeScanResult::isLCSCBarcode($input)) {
	        return $this->parseLCSCBarcode($input);
	    }

        //Try amazon barcode
        if (AmazonBarcodeScanResult::isAmazonBarcode($trimmed)) {
            return new AmazonBarcodeScanResult($trimmed);
        }

        // Try TME barcode
        if (TMEBarcodeScanResult::isTMEBarcode($input)) {
            return TMEBarcodeScanResult::parse($input);
        }

        throw new InvalidArgumentException('Unknown barcode');
    }

    private function parseGTINBarcode(string $input): GTINBarcodeScanResult
    {
        return new GTINBarcodeScanResult($input);
    }

    /**
     * Same as parseGTINBarcode(), but returns null if there is no part with this GTIN
     */
    private function parseExistingGTINBarcode(string $input): ?GTINBarcodeScanResult
    {
        if (!GTINBarcodeScanResult::isValidGTIN($input)
            || $this->entityManager->getRepository(Part::class)->count(['gtin' => GTIN::getEquivalentForms($input)]) === 0) {
            return null;
        }

        return $this->parseGTINBarcode($input);
    }

    private function parseEIGP114Barcode(string $input): EIGP114BarcodeScanResult
    {
        return EIGP114BarcodeScanResult::parseFormat06Code($input);
    }

    private function parseLCSCBarcode(string $input): LCSCBarcodeScanResult
    {
        return LCSCBarcodeScanResult::parse($input);
    }


    /**
     * Finds the first element, whose field has exactly the given value. If there is none, the whitespace around the value
     * is ignored.
     * @template T of Part|PartLot
     * @param class-string<T> $class
     * @return T|null
     */
    private function findByExactOrTrimmedValue(string $class, string $field, string $value): Part|PartLot|null
    {
        foreach (array_unique([$value, trim($value)]) as $candidate) {
            $element = $candidate === '' ? null : $this->entityManager->getRepository($class)->findOneBy([$field => $candidate]);
            if ($element !== null) {
                return $element;
            }
        }

        return null;
    }

    private function parseUserDefinedBarcode(string $input): ?LocalBarcodeScanResult
    {
        $lot = $this->findByExactOrTrimmedValue(PartLot::class, 'user_barcode', $input);
        if ($lot === null) {
            return null;
        }

        return new LocalBarcodeScanResult(
            target_type: LabelSupportedElement::PART_LOT,
            target_id: $lot->getID(),
            source_type: BarcodeSourceType::USER_DEFINED
        );
    }

    private function parseIPNBarcode(string $input): ?LocalBarcodeScanResult
    {
        $part = $this->findByExactOrTrimmedValue(Part::class, 'ipn', $input);
        if ($part === null) {
            return null;
        }

        return new LocalBarcodeScanResult(
            target_type: LabelSupportedElement::PART,
            target_id: $part->getID(),
            source_type: BarcodeSourceType::IPN
        );
    }

    /**
     * This function tries to interpret the given barcode content as an internal barcode.
     * If the barcode could not be parsed at all, null is returned. If the barcode is a valid format, but could
     * not be found in the database, an exception is thrown.
     * @param  string  $input
     * @return LocalBarcodeScanResult|null
     */
    private function parseInternalBarcode(string $input): ?LocalBarcodeScanResult
    {
        $input = trim($input);
        $matches = [];

        //Some scanner output '-' as ß, so replace it (ß is never used, so we can replace it safely)
        $input = str_replace('ß', '-', $input);

        //Extract parts from QR code's URL
        if (preg_match('#^https?://.*/scan/(\w+)/(\d+)/?$#', $input, $matches)
            && isset(self::QR_TYPE_MAP[strtolower($matches[1])])) {
            return new LocalBarcodeScanResult(
                target_type:  self::QR_TYPE_MAP[strtolower($matches[1])],
                target_id: (int) $matches[2],
                source_type: BarcodeSourceType::INTERNAL
            );
        }

        //New Code39 barcode use L0001 format
        if (preg_match('#^([A-Z])(\d{4,})$#', $input, $matches)) {
            $prefix = $matches[1];
            $id = (int) $matches[2];

            //Not an internal barcode, but it could still be one of the other types (e.g. an IPN)
            if (!isset(self::PREFIX_TYPE_MAP[$prefix])) {
                return null;
            }

            return new LocalBarcodeScanResult(
                target_type:  self::PREFIX_TYPE_MAP[$prefix],
                target_id: $id,
                source_type: BarcodeSourceType::INTERNAL
            );
        }

        //During development the L-000001 format was used
        if (preg_match('#^(\w)-(\d{6,})$#', $input, $matches)) {
            $prefix = $matches[1];
            $id = (int) $matches[2];

            //Not an internal barcode, but it could still be one of the other types (e.g. an IPN)
            if (!isset(self::PREFIX_TYPE_MAP[$prefix])) {
                return null;
            }

            return new LocalBarcodeScanResult(
                target_type:  self::PREFIX_TYPE_MAP[$prefix],
                target_id: $id,
                source_type: BarcodeSourceType::INTERNAL
            );
        }

        //Legacy Part-DB location labels used $L00336 format
        if (preg_match('#^\$L(\d{5,})$#', $input, $matches)) {
            return new LocalBarcodeScanResult(
                target_type: LabelSupportedElement::STORELOCATION,
                target_id: (int) $matches[1],
                source_type: BarcodeSourceType::INTERNAL
            );
        }

        //Legacy Part-DB used EAN8 barcodes for part labels. Format 0000001(2) (note the optional 8th digit => checksum)
        if (preg_match('#^(\d{7})\d?$#', $input, $matches)) {
            return new LocalBarcodeScanResult(
                target_type: LabelSupportedElement::PART,
                target_id: (int) $matches[1],
                source_type: BarcodeSourceType::INTERNAL
            );
        }

        //This function abstain from further parsing
        return null;
    }
}
