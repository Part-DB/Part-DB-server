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

    /** The columns, which are shown by default, if nothing else is configured */
    private const array PARTS_DEFAULT_COLUMNS = [PartTableColumns::NAME, PartTableColumns::DESCRIPTION,
        PartTableColumns::CATEGORY, PartTableColumns::FOOTPRINT, PartTableColumns::MANUFACTURER,
        PartTableColumns::LOCATION, PartTableColumns::AMOUNT, PartTableColumns::CUSTOM_PART_STATE];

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
    public array $partsDefaultColumns = self::PARTS_DEFAULT_COLUMNS;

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

    /**
     * Parses the comma separated list of column names from the TABLE_PARTS_DEFAULT_COLUMNS env variable.
     * These settings are needed on every page, so an invalid entry must not throw an exception: It is just skipped.
     * @return PartTableColumns[]
     */
    public static function mapPartsDefaultColumnsEnv(string $columns): array
    {
        $ret = [];
        foreach (explode(',', $columns) as $column) {
            $column = trim($column);
            if ($column === '') {
                continue;
            }

            $enum = PartTableColumns::tryFrom($column);
            if ($enum === null) {
                //There is no logger available in this static context
                error_log("Invalid column '$column' in TABLE_PARTS_DEFAULT_COLUMNS. The column is skipped.");
                continue;
            }

            if (!in_array($enum, $ret, true)) {
                $ret[] = $enum;
            }
        }

        return $ret === [] ? self::PARTS_DEFAULT_COLUMNS : $ret;
    }

}
