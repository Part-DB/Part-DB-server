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

namespace App\Settings\BehaviorSettings;

use App\Services\ValueHistory\ValueHistoryMetric;
use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\ParameterTypes\ArrayType;
use Jbtronics\SettingsBundle\ParameterTypes\EnumType;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Translation\TranslatableMessage as TM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Which values of the parts are recorded in their value history, and how the history is shown.
 * @see \App\Services\ValueHistory\ValueHistoryRecorder
 */
#[Settings(name: 'value_history', label: new TM('settings.behavior.value_history'), description: new TM('settings.behavior.value_history.help'))]
#[SettingsIcon('fa-chart-line')]
class ValueHistorySettings
{
    use SettingsTrait;

    #[SettingsParameter(label: new TM('settings.behavior.value_history.enabled'),
        description: new TM('settings.behavior.value_history.enabled.help'))]
    public bool $enabled = true;

    /** @var ValueHistoryMetric[] */
    #[SettingsParameter(ArrayType::class,
        label: new TM('settings.behavior.value_history.metrics'),
        description: new TM('settings.behavior.value_history.metrics.help'),
        options: ['type' => EnumType::class, 'options' => ['class' => ValueHistoryMetric::class]],
        formType: \Symfony\Component\Form\Extension\Core\Type\EnumType::class,
        formOptions: ['class' => ValueHistoryMetric::class, 'multiple' => true, 'expanded' => true, 'required' => false],
    )]
    #[Assert\Unique()]
    #[Assert\All([new Assert\Type(ValueHistoryMetric::class)])]
    public array $metrics = [ValueHistoryMetric::SUPPLIER_STOCK, ValueHistoryMetric::SUPPLIER_LEAD_TIME,
        ValueHistoryMetric::SUPPLIER_PRICE, ValueHistoryMetric::INSTOCK, ValueHistoryMetric::PARAMETER];

    /**
     * @var string The names of the parameters whose values are recorded, one per line. * and ? can be used as wildcards.
     */
    #[SettingsParameter(label: new TM('settings.behavior.value_history.parameters'),
        description: new TM('settings.behavior.value_history.parameters.help'),
        formType: TextareaType::class, formOptions: ['required' => false, 'attr' => ['rows' => 4, 'placeholder' => "Voltage\nSupplier: *"]],
    )]
    #[Assert\Length(max: 5000)]
    public string $parameters = '';

    /**
     * @var string The quantities, at which the unit price of each supplier is recorded, separated by commas
     */
    #[SettingsParameter(label: new TM('settings.behavior.value_history.price_quantities'),
        description: new TM('settings.behavior.value_history.price_quantities.help'),
        formOptions: ['attr' => ['placeholder' => '1, 100, 1000']],
    )]
    #[Assert\Regex(pattern: '/^\s*\d+(\.\d+)?\s*(,\s*\d+(\.\d+)?\s*){0,9}$/')]
    public string $priceQuantities = '1';

    #[SettingsParameter(label: new TM('settings.behavior.value_history.retention_days'),
        description: new TM('settings.behavior.value_history.retention_days.help'))]
    #[Assert\Range(min: 0, max: 36500)]
    public int $retentionDays = 730;

    #[SettingsParameter(label: new TM('settings.behavior.value_history.chart_position'),
        description: new TM('settings.behavior.value_history.chart_position.help'))]
    public ValueHistoryChartPosition $chartPosition = ValueHistoryChartPosition::TAB;

    /** @var ValueHistoryMetric[] */
    #[SettingsParameter(ArrayType::class,
        label: new TM('settings.behavior.value_history.default_metrics'),
        description: new TM('settings.behavior.value_history.default_metrics.help'),
        options: ['type' => EnumType::class, 'options' => ['class' => ValueHistoryMetric::class]],
        formType: \Symfony\Component\Form\Extension\Core\Type\EnumType::class,
        formOptions: ['class' => ValueHistoryMetric::class, 'multiple' => true, 'expanded' => true, 'required' => false],
    )]
    #[Assert\Unique()]
    #[Assert\All([new Assert\Type(ValueHistoryMetric::class)])]
    public array $defaultMetrics = [ValueHistoryMetric::SUPPLIER_STOCK, ValueHistoryMetric::SUPPLIER_LEAD_TIME];

    #[SettingsParameter(label: new TM('settings.behavior.value_history.default_range_days'),
        description: new TM('settings.behavior.value_history.default_range_days.help'))]
    #[Assert\Range(min: 0, max: 36500)]
    public int $defaultRangeDays = 90;

    #[SettingsParameter(label: new TM('settings.behavior.value_history.combine_suppliers'),
        description: new TM('settings.behavior.value_history.combine_suppliers.help'))]
    public bool $combineSuppliers = true;

    #[SettingsParameter(label: new TM('settings.behavior.value_history.line_style'))]
    public ValueHistoryLineStyle $lineStyle = ValueHistoryLineStyle::STEPPED;

    #[SettingsParameter(label: new TM('settings.behavior.value_history.chart_height'),
        description: new TM('settings.behavior.value_history.chart_height.help'))]
    #[Assert\Range(min: 150, max: 2000)]
    public int $chartHeight = 320;

    /**
     * Returns whether the values of the given metric are recorded.
     */
    public function isRecorded(ValueHistoryMetric $metric): bool
    {
        return $this->enabled && in_array($metric, $this->metrics, true);
    }

    /**
     * Returns the patterns of the parameter names to record, as regular expressions.
     * @return string[]
     */
    public function getParameterPatterns(): array
    {
        $patterns = [];
        foreach (preg_split('/\R/u', $this->parameters) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $regex = strtr(preg_quote($line, '/'), ['\*' => '.*', '\?' => '.']);
            $patterns[] = '/^'.$regex.'$/iu';
        }

        return $patterns;
    }

    /**
     * Returns the quantities at which the prices are recorded.
     * (Not named getPriceQuantities(), as the form would then read the setting through this method.)
     * @return float[]
     */
    public function getRecordedPriceQuantities(): array
    {
        $quantities = [];
        foreach (explode(',', $this->priceQuantities) as $quantity) {
            if (is_numeric(trim($quantity)) && (float) $quantity > 0) {
                $quantities[] = (float) $quantity;
            }
        }

        return array_values(array_unique($quantities, SORT_REGULAR));
    }
}
