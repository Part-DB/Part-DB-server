<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Entity\LogSystem;

use App\Exceptions\EntityNotSupportedException;
use App\Services\ElementTypes;

/**
 * The type of the element targeted by a log entry, as it is stored in the database. The numbers must never be changed or reused.
 *
 * Except for NONE, every case must have the same name as the ElementTypes case it represents. Everything else
 * (class, label, etc.) is derived from there.
 */
enum LogTargetType: int
{
    case NONE = 0;
    case USER = 1;
    case ATTACHMENT = 2;
    case ATTACHMENT_TYPE = 3;
    case CATEGORY = 4;
    case PROJECT = 5;
    case PROJECT_BOM_ENTRY = 6;
    case FOOTPRINT = 7;
    case GROUP = 8;
    case MANUFACTURER = 9;
    case PART = 10;
    case STORAGE_LOCATION = 11;
    case SUPPLIER = 12;
    case PART_LOT = 13;
    case CURRENCY = 14;
    case ORDERDETAIL = 15;
    case PRICEDETAIL = 16;
    case MEASUREMENT_UNIT = 17;
    case PARAMETER = 18;
    case LABEL_PROFILE = 19;

    case PART_ASSOCIATION = 20;
    case BULK_INFO_PROVIDER_IMPORT_JOB = 21;
    case BULK_INFO_PROVIDER_IMPORT_JOB_PART = 22;
    case PART_CUSTOM_STATE = 23;
    case PLANNED_BUILD = 24;
    case PART_LOT_RESERVATION = 25;
    case TAG = 26;
    case CUSTOM_VIEW = 27;

    /**
     * Returns the element type represented by this target type or null if the target type is NONE.
     */
    public function toElementType(): ?ElementTypes
    {
        return $this === self::NONE ? null : ElementTypes::{$this->name};
    }

    /**
     * Returns the class name of the target type or null if the target type is NONE.
     * @return class-string|null
     */
    public function toClass(): ?string
    {
        return $this->toElementType()?->getEntityClass();
    }

    /**
     * Returns the translation key for the label of this target type.
     */
    public function getLabelKey(): string
    {
        return $this->toElementType()?->getDefaultLabelKey() ?? 'log.target_type.none';
    }

    /**
     * Determines the target type from the given class name or object.
     * @param  object|string  $element
     * @phpstan-param object|class-string $element
     * @throws EntityNotSupportedException if the class is not a valid log target
     * @return self
     */
    public static function fromElementClass(object|string $element): self
    {
        $elementType = ElementTypes::fromClass($element);

        return array_find(self::cases(), static fn(self $case): bool => $case->name === $elementType->name)
            ?? throw new EntityNotSupportedException("The element type $elementType->name is not a valid log target type.");
    }
}
