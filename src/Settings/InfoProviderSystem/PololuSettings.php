<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2025 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\Settings\InfoProviderSystem;

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Metadata\EnvVarMode;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Translation\TranslatableMessage as TM;
use Symfony\Component\Validator\Constraints as Assert;

#[Settings(label: new TM("settings.ips.pololu"), description: new TM("settings.ips.pololu.help"))]
#[SettingsIcon("fa-plug")]
class PololuSettings
{
    use SettingsTrait;

    #[SettingsParameter(label: new TM("settings.ips.lcsc.enabled"),
        envVar: "bool:PROVIDER_POLOLU_ENABLED", envVarMode: EnvVarMode::OVERWRITE)]
    public bool $enabled = false;

    /** @var int The minimum time in seconds between two page requests to pololu.com */
    #[SettingsParameter(label: new TM("settings.ips.pololu.requestDelay"), description: new TM("settings.ips.pololu.requestDelay.help"),
        formType: IntegerType::class, formOptions: ["attr" => ["min" => 0, "max" => 30]],
        envVar: "int:PROVIDER_POLOLU_REQUEST_DELAY", envVarMode: EnvVarMode::OVERWRITE)]
    #[Assert\Range(min: 0, max: 30)]
    public int $requestDelay = 1;
}
