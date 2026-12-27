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

namespace App\Entity\LogSystem;

use Doctrine\ORM\Mapping as ORM;

/**
 * This log entry is created when the settings of the instance are changed.
 */
#[ORM\Entity]
class ConfigChangedLogEntry extends AbstractLogEntry
{
    protected string $typeString = 'config_changed';

    /**
     * @param  string  $settings_name The name of the settings group that was changed
     * @param  array<string, mixed>  $old_data The old values of the changed settings. Must not contain any secrets!
     * @param  array<string, mixed>  $new_data The new values of the changed settings. Must not contain any secrets!
     */
    public function __construct(string $settings_name, array $old_data, array $new_data)
    {
        parent::__construct();
        $this->level = LogLevel::NOTICE;

        $this->extra['s'] = $settings_name;
        $this->extra['d'] = $old_data;
        $this->extra['n'] = $new_data;
    }

    /**
     * Returns the name of the changed settings group, or null for entries created by very old versions.
     */
    public function getSettingsName(): ?string
    {
        return $this->extra['s'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOldData(): array
    {
        return isset($this->extra['s']) ? $this->extra['d'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getNewData(): array
    {
        return isset($this->extra['s']) ? $this->extra['n'] : [];
    }

    public function hasOldDataInformation(): bool
    {
        return $this->getOldData() !== [];
    }

    public function hasNewDataInformation(): bool
    {
        return $this->getNewData() !== [];
    }
}
