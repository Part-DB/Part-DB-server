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

use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\Parts\PricedetailHelper;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use App\Settings\SystemSettings\LocalizationSettings;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Determines the current values of a part, which are recorded in its value history (depending on the settings).
 * @see \App\Tests\Services\ValueHistory\ValueHistoryCollectorTest
 */
class ValueHistoryCollector
{
    public function __construct(
        private readonly ValueHistorySettings $settings,
        private readonly PricedetailHelper $pricedetailHelper,
        private readonly LocalizationSettings $localizationSettings,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Returns the metrics which are recorded.
     * @return ValueHistoryMetric[]
     */
    public function getRecordedMetrics(): array
    {
        if (!$this->settings->enabled) {
            return [];
        }

        return array_values(array_filter(ValueHistoryMetric::cases(), $this->settings->isRecorded(...)));
    }

    /**
     * Returns the current values of the given part, of all recorded metrics. Values which are not known are left out.
     * @return ValueHistorySample[]
     */
    public function collect(Part $part): array
    {
        $samples = [];
        foreach ($this->getRecordedMetrics() as $metric) {
            $samples = [...$samples, ...match ($metric) {
                ValueHistoryMetric::SUPPLIER_STOCK, ValueHistoryMetric::SUPPLIER_LEAD_TIME => $this->collectAvailability($part, $metric),
                ValueHistoryMetric::SUPPLIER_PRICE => $this->collectPrices($part),
                ValueHistoryMetric::INSTOCK => $this->collectInstock($part),
                ValueHistoryMetric::PARAMETER => $this->collectParameters($part),
            }];
        }

        return $samples;
    }

    /**
     * Returns the series key of the given orderdetail.
     */
    public static function orderdetailSeries(Orderdetail $orderdetail): string
    {
        return 'orderdetail:'.$orderdetail->getID();
    }

    /**
     * Returns the quantity (as text) a series of the metric SUPPLIER_PRICE belongs to.
     */
    public static function priceQuantityOfSeries(string $series): string
    {
        //Built as "orderdetail:ID:quantity", see collectPrices()
        return explode(':', $series, 3)[2] ?? '';
    }

    /**
     * Returns the name of the given orderdetail shown in the chart: the supplier and the order number.
     */
    public static function orderdetailLabel(Orderdetail $orderdetail): string
    {
        $label = $orderdetail->getSupplier()?->getName() ?? '?';
        if ($orderdetail->getSupplierPartNr() !== '') {
            $label .= ' ('.$orderdetail->getSupplierPartNr().')';
        }

        return $label;
    }

    /**
     * Returns the series key of the given parameter name.
     */
    public static function parameterSeries(string $name): string
    {
        return mb_substr(trim($name), 0, PartValueHistoryEntry::SERIES_MAX_LENGTH);
    }

    /**
     * Returns whether the parameter with the given name is recorded.
     */
    public function isParameterRecorded(string $name): bool
    {
        foreach ($this->settings->getParameterPatterns() as $pattern) {
            if (preg_match($pattern, trim($name)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the numeric value of a parameter: the typical value, or the middle of the range, or the only limit given.
     * If the parameter has only a text value, which is a number (as e.g. written by scripts), that number is used.
     */
    public static function parameterValue(AbstractParameter $parameter): ?float
    {
        return self::numericValue($parameter->getValueMin(), $parameter->getValueTypical(), $parameter->getValueMax(),
            $parameter->getValueText());
    }

    /**
     * Returns the numeric value of a parameter with the given values, see parameterValue().
     */
    public static function numericValue(?float $min, ?float $typical, ?float $max, string $text): ?float
    {
        return $typical
            ?? ($min !== null && $max !== null ? ($min + $max) / 2 : null)
            ?? $max ?? $min
            ?? self::parseNumber($text);
    }

    /**
     * Parses a text which consists only of a number, e.g. "1234", "-12.5", "1,5", "1.234.567" or "1,234.5".
     * If there is only one separator, it is treated as the decimal separator. If the same separator is used several
     * times, it separates the thousands. If both are used, the last one is the decimal separator.
     */
    public static function parseNumber(string $text): ?float
    {
        //Spaces and apostrophes are used as thousands separators, too
        $text = preg_replace("/[\\s'\u{2019}\u{00A0}\u{202F}]/u", '', $text) ?? '';
        if (preg_match('/^[-+]?\d+(?:[.,]\d+)*$/', $text) !== 1) {
            return null;
        }

        $dots = substr_count($text, '.');
        $commas = substr_count($text, ',');
        if ($dots > 0 && $commas > 0) {
            //The last one is the decimal separator
            $decimal = strrpos($text, '.') > strrpos($text, ',') ? '.' : ',';
            $thousands = $decimal === '.' ? ',' : '.';
            if (substr_count($text, $decimal) > 1) {
                return null;
            }
            $text = str_replace([$thousands, $decimal], ['', '.'], $text);
        } elseif ($dots > 1 || $commas > 1) {
            $text = str_replace(['.', ','], '', $text);
        } else {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    /**
     * @return ValueHistorySample[]
     */
    private function collectAvailability(Part $part, ValueHistoryMetric $metric): array
    {
        $samples = [];
        foreach ($part->getOrderdetails() as $orderdetail) {
            $retrieved_at = $orderdetail->getAvailableAmountUpdatedAt();
            $value = $metric === ValueHistoryMetric::SUPPLIER_STOCK ? $orderdetail->getAvailableAmount() : $orderdetail->getLeadTimeDays();
            if ($retrieved_at === null || $value === null || $orderdetail->getID() === null) {
                continue;
            }
            $samples[] = new ValueHistorySample($metric, self::orderdetailSeries($orderdetail), self::orderdetailLabel($orderdetail),
                (float) $value, $metric === ValueHistoryMetric::SUPPLIER_LEAD_TIME ? 'd' : '', $retrieved_at);
        }

        return $samples;
    }

    /**
     * @return ValueHistorySample[]
     */
    private function collectPrices(Part $part): array
    {
        $samples = [];
        $currency = $this->localizationSettings->baseCurrency;
        foreach ($part->getOrderdetails() as $orderdetail) {
            if ($orderdetail->getID() === null) {
                continue;
            }
            foreach ($this->settings->getRecordedPriceQuantities() as $quantity) {
                $pricedetail = $orderdetail->findPriceForQty($quantity);
                if (!$pricedetail instanceof Pricedetail) {
                    continue;
                }
                $price = $this->pricedetailHelper->convertMoneyToCurrency($pricedetail->getPricePerUnit(), $pricedetail->getCurrency());
                if (!$price instanceof BigDecimal) {
                    //The price can not be converted to the base currency
                    continue;
                }
                $quantity_text = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
                $samples[] = new ValueHistorySample(ValueHistoryMetric::SUPPLIER_PRICE,
                    self::orderdetailSeries($orderdetail).':'.$quantity_text,
                    self::orderdetailLabel($orderdetail).' @ '.$quantity_text,
                    $price->toFloat(), $currency);
            }
        }

        return $samples;
    }

    /**
     * The own stock is read from the database (and not from the loaded lots of the part), as another request could have
     * changed other lots of the part in the meantime. The same lots are counted as in Part::getAmountSum().
     * @return ValueHistorySample[]
     */
    private function collectInstock(Part $part): array
    {
        if ($part->getID() === null) {
            return [];
        }

        $stock = $this->em->createQuery('SELECT COUNT(lot.id) AS lots, SUM(CASE WHEN lot.instock_unknown = false'
            .' AND (lot.expiration_date IS NULL OR lot.expiration_date >= :now) THEN lot.amount ELSE 0 END) AS amount'
            .' FROM '.PartLot::class.' lot WHERE lot.part = :part')
            ->setParameter('part', $part->getID())
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->getSingleResult();
        //A part which is not stocked at all has no own stock to show
        if ((int) $stock['lots'] === 0) {
            return [];
        }

        $amount = (float) $stock['amount'];

        return [new ValueHistorySample(ValueHistoryMetric::INSTOCK, 'total', '', $part->useFloatAmount() ? $amount : round($amount),
            $part->getPartUnit()?->getUnit() ?? '')];
    }

    /**
     * @return ValueHistorySample[]
     */
    private function collectParameters(Part $part): array
    {
        $samples = [];
        foreach ($part->getParameters() as $parameter) {
            $series = self::parameterSeries($parameter->getName());
            //If several parameters have the same name, the first one is used
            if ($series === '' || isset($samples[$series]) || !$this->isParameterRecorded($parameter->getName())) {
                continue;
            }
            $value = self::parameterValue($parameter);
            if ($value !== null) {
                $samples[$series] = new ValueHistorySample(ValueHistoryMetric::PARAMETER, $series, trim($parameter->getName()),
                    $value, $parameter->getUnit());
            }
        }

        return array_values($samples);
    }
}
