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

namespace App\Settings\AISettings;

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Metadata\EnvVarMode;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\TranslatableMessage as TM;

#[Settings(label: new TM("settings.misc.mcp"))]
#[SettingsIcon("fa-robot")]
class McpSettings
{
    use SettingsTrait;

    #[SettingsParameter(
        label: new TM("settings.misc.mcp.enabled"),
        description: new TM("settings.misc.mcp.enabled.help"),
        envVar: "bool:MCP_ENABLED",
        envVarMode: EnvVarMode::OVERWRITE,
    )]
    public bool $enabled = false;

    #[SettingsParameter(
        label: new TM("settings.misc.mcp.editing_enabled"),
        description: new TM("settings.misc.mcp.editing_enabled.help"),
        envVar: "bool:MCP_EDITING_ENABLED",
        envVarMode: EnvVarMode::OVERWRITE,
    )]
    public bool $editingEnabled = false;

    /**
     * Global admin kill-switch for the write MCP tools (create_part, update_part, delete_part, add_part_attachment,
     * and the stock-adjustment tools), independent of any individual user's permissions or API token scope. Every
     * write processor calls this first, before doing anything else, so a disabled setting fails fast and uniformly.
     */
    public function assertEditingEnabled(): void
    {
        if (!$this->editingEnabled) {
            throw new AccessDeniedException('Editing via MCP tools is disabled. An administrator must enable "Enable part-editing MCP tools" in the system settings (AI tab) first.');
        }
    }
}
