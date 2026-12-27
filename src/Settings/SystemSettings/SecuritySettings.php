<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Settings\SystemSettings;

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Metadata\EnvVarMode;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Translation\TranslatableMessage as TM;

#[Settings(label: new TM("settings.system.security"))]
#[SettingsIcon("fa-shield-halved")]
class SecuritySettings
{
    use SettingsTrait;

    /**
     * @var bool Whether users can log in with a security key or passkey only, if they have enabled this for their key
     */
    #[SettingsParameter(
        label: new TM("settings.system.security.passwordlessLogin"),
        description: new TM("settings.system.security.passwordlessLogin.description"),
        envVar: 'bool:ALLOW_PASSWORDLESS_LOGIN', envVarMode: EnvVarMode::OVERWRITE)]
    public bool $allowPasswordlessLogin = false;
}
