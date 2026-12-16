<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Metadata\EnvVarMode;
use Jbtronics\SettingsBundle\ParameterTypes\ArrayType;
use Jbtronics\SettingsBundle\ParameterTypes\EnumType;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Translation\TranslatableMessage as TM;
use Symfony\Component\Validator\Constraints as Assert;

#[Settings(label: new TM("settings.behavior.table"))]
#[SettingsIcon('fa-table')]
class TableSettings
{
    use SettingsTrait;

    #[SettingsParameter(
        label: new TM("settings.behavior.table.default_page_size"),
        description: new TM("settings.behavior.table.default_page_size.help"),
        envVar: "int:TABLE_DEFAULT_PAGE_SIZE",
        envVarMode: EnvVarMode::OVERWRITE,
    )]
    #[Assert\AtLeastOneOf(constraints:
        [
            new Assert\Positive(),
            new Assert\EqualTo(value: -1)
        ]
    )]
    public int $fullDefaultPageSize = 50;


    /** @var PartTableColumns[] */
    #[SettingsParameter(ArrayType::class,
        label: new TM("settings.behavior.table.parts_default_columns"),
        description: new TM("settings.behavior.table.parts_default_columns.help"),
        options: ['type' => EnumType::class, 'options' => ['class' => PartTableColumns::class]],
        formType: \Symfony\Component\Form\Extension\Core\Type\EnumType::class,
        formOptions: ['class' => PartTableColumns::class, 'multiple' => true, 'ordered' => true],
        envVar: "TABLE_PARTS_DEFAULT_COLUMNS", envVarMode: EnvVarMode::OVERWRITE, envVarMapper: [self::class, 'mapPartsDefaultColumnsEnv']
    )]
    #[Assert\NotBlank()]
    #[Assert\Unique()]
    #[Assert\All([new Assert\Type(PartTableColumns::class)])]
    public array $partsDefaultColumns = [PartTableColumns::NAME, PartTableColumns::DESCRIPTION,
        PartTableColumns::CATEGORY, PartTableColumns::FOOTPRINT, PartTableColumns::MANUFACTURER,
        PartTableColumns::LOCATION, PartTableColumns::AMOUNT, PartTableColumns::CUSTOM_PART_STATE];

    /** @var BomTableColumns[] */
    #[SettingsParameter(ArrayType::class,
        label: new TM("settings.behavior.table.bom_default_columns"),
        description: new TM("settings.behavior.table.bom_default_columns.help"),
        options: ['type' => EnumType::class, 'options' => ['class' => BomTableColumns::class]],
        formType: \Symfony\Component\Form\Extension\Core\Type\EnumType::class,
        formOptions: ['class' => BomTableColumns::class, 'multiple' => true],
        envVar: "TABLE_BOM_DEFAULT_COLUMNS", envVarMode: EnvVarMode::OVERWRITE, envVarMapper: [self::class, 'mapBomDefaultColumnsEnv']
    )]
    #[Assert\NotBlank()]
    #[Assert\Unique()]
    #[Assert\All([new Assert\Type(BomTableColumns::class)])]
    public array $bomDefaultColumns = [BomTableColumns::QUANTITY, BomTableColumns::PART_ID, BomTableColumns::NAME,
        BomTableColumns::DESCRIPTION, BomTableColumns::CATEGORY, BomTableColumns::FOOTPRINT, BomTableColumns::MANUFACTURER,
        BomTableColumns::MANUFACTURING_STATUS, BomTableColumns::MOUNTNAMES];

    #[SettingsParameter(label: new TM("settings.behavior.table.preview_image_min_width"),
        formOptions: ['attr' => ['min' => 1, 'max' => 100]],
        envVar: "int:TABLE_IMAGE_PREVIEW_MIN_SIZE", envVarMode: EnvVarMode::OVERWRITE
    )]
    #[Assert\Range(min: 1, max: 100)]
    public int $previewImageMinWidth = 20;

    #[SettingsParameter(label: new TM("settings.behavior.table.preview_image_max_width"),
        formOptions: ['attr' => ['min' => 1, 'max' => 100]],
        envVar: "int:TABLE_IMAGE_PREVIEW_MAX_SIZE", envVarMode: EnvVarMode::OVERWRITE
    )]
    #[Assert\Range(min: 1, max: 100)]
    #[Assert\GreaterThanOrEqual(propertyPath: 'previewImageMinWidth')]
    public int $previewImageMaxWidth = 35;

    public static function mapPartsDefaultColumnsEnv(string $columns): array
    {
        $exploded = explode(',', $columns);
        $ret = [];
        foreach ($exploded as $column) {
            $enum = PartTableColumns::tryFrom($column);
            if (!$enum) {
                throw new \InvalidArgumentException("Invalid column '$column' in TABLE_PARTS_DEFAULT_COLUMNS");
            }

            $ret[] = $enum;
        }

        return $ret;
    }

    /**
     * @return BomTableColumns[]
     */
    public static function mapBomDefaultColumnsEnv(string $columns): array
    {
        $ret = [];
        foreach (explode(',', $columns) as $column) {
            $enum = BomTableColumns::tryFrom(trim($column));
            if (!$enum) {
                throw new \InvalidArgumentException("Invalid column '$column' in TABLE_BOM_DEFAULT_COLUMNS");
            }

            $ret[] = $enum;
        }

        return $ret;
    }

    /**
     * Returns an identifier of the configured default columns of the given table. The tables save their state (e.g. the
     * visibility of the columns) in the browser under a key containing it, so a saved state is discarded when an
     * administrator changes the default columns. As the saved state refers to the columns by their position, it would
     * otherwise show the wrong columns, if the order of the columns changed, and hide the new default columns anyway.
     * @param  string  $table Either "parts" or "bom"
     */
    public function getDefaultColumnsStateKey(string $table): string
    {
        $columns = match ($table) {
            'parts' => $this->partsDefaultColumns,
            'bom' => $this->bomDefaultColumns,
            default => throw new \InvalidArgumentException("Unknown table '$table'"),
        };

        return hash('crc32b', implode(',', array_map(static fn (\BackedEnum $c): string => (string) $c->value, $columns)));
    }
}
