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

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the BOM table of a project, whose visibility can be configured.
 * The values are the names of the columns in ProjectBomEntriesDataTable.
 */
enum BomTableColumns : string implements TranslatableInterface
{
    case ID = "id";
    case QUANTITY = "quantity";
    case PART_ID = "partId";
    case NAME = "name";
    case IPN = "ipn";
    case DESCRIPTION = "description";
    case CATEGORY = "category";
    case FOOTPRINT = "footprint";
    case MANUFACTURER = "manufacturer";
    case MANUFACTURING_STATUS = "manufacturing_status";
    case CUSTOM_PART_STATE = "partCustomState";
    case SUPPLIER_AVAILABLE_AMOUNT = "supplier_available_amount";
    case MOUNTNAMES = "mountnames";
    case INSTOCK_AMOUNT = "instockAmount";
    case STORAGE_LOCATION = "storelocation";
    case PRICE = "price";
    case EXT_PRICE = "ext_price";
    case ADDED_DATE = "addedDate";
    case LAST_MODIFIED = "lastModified";
    case COMMENT = "comment";
    case TAGS = "tags";

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        $key = match($this) {
            self::QUANTITY => 'project.bom.quantity',
            self::PART_ID => 'project.bom.part_id',
            self::MANUFACTURING_STATUS => 'part.table.manufacturingStatus',
            self::MOUNTNAMES => 'project.bom.mountnames',
            self::INSTOCK_AMOUNT => 'project.bom.instockAmount',
            self::STORAGE_LOCATION => 'part.table.storeLocations',
            self::PRICE => 'project.bom.price',
            self::EXT_PRICE => 'project.bom.ext_price',
            self::COMMENT => 'project.bom.comment',
            default => 'part.table.' . $this->value,
        };

        return $translator->trans($key, locale: $locale);
    }
}
