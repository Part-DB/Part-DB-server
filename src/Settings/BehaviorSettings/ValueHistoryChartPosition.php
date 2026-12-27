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
 * Where the value history chart is shown on the part info page.
 */
enum ValueHistoryChartPosition: string implements TranslatableInterface
{
    /** In an own tab "Value history" */
    case TAB = 'tab';
    /** Below the shopping information */
    case SUPPLIERS = 'suppliers';
    /** Not at all (the history is still recorded, if enabled) */
    case HIDDEN = 'hidden';

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('settings.behavior.value_history.chart_position.'.$this->value, locale: $locale);
    }
}
