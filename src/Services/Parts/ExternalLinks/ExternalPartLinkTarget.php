<?php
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

declare(strict_types=1);

namespace App\Services\Parts\ExternalLinks;

/**
 * The kind of element an external link definition is shown on.
 */
enum ExternalPartLinkTarget: string
{
    /** The link is shown on parts. This is the default for definitions which do not specify a target. */
    case PART = 'part';
    /** The link is shown on projects. */
    case PROJECT = 'project';

    /**
     * Returns the placeholders a URL template may use for this kind of element.
     * @return string[]
     */
    public function allowedPlaceholders(): array
    {
        return match ($this) {
            self::PART => ExternalPartLinkTemplateValidator::ALLOWED_PLACEHOLDERS,
            self::PROJECT => ['ipn', 'name', 'id'],
        };
    }

    public function toTranslationKey(): string
    {
        return 'external_part_link.target.' . $this->value;
    }
}
