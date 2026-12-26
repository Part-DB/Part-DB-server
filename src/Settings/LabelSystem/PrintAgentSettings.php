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

namespace App\Settings\LabelSystem;

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Translation\TranslatableMessage as TM;

#[Settings(name: 'print_agent', label: new TM("settings.label_system.print_agent"))]
#[SettingsIcon("fa-print")]
class PrintAgentSettings
{
    use SettingsTrait;

    #[SettingsParameter(
        label: new TM("settings.label_system.print_agent.enabled"),
        description: new TM("settings.label_system.print_agent.enabled.help"),
    )]
    public bool $localPrintAgentEnabled = false;

    #[SettingsParameter(
        label: new TM("settings.label_system.print_agent.jobs_enabled"),
        description: new TM("settings.label_system.print_agent.jobs_enabled.help"),
    )]
    public bool $printJobsEnabled = false;
}
