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


namespace App\Services\AI;

use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Gives access to the AI platforms that are enabled in the settings.
 *
 * Whether a platform is enabled is checked on every call, and the platforms are fetched from the container only when
 * they are needed. The platform services are not shared (see SettingsDependentServicesPass), so each one is built with
 * the current settings (endpoint, API key, timeout), also in worker mode where this service lives across requests.
 */
final readonly class AIPlatformRegistry
{
    /**
     * @param ContainerInterface $platforms The platforms, indexed by their service tag name (e.g. "openrouter", "lmstudio")
     */
    public function __construct(
        private SettingsManagerInterface $settingsManager,
        #[AutowireLocator(services: 'ai.platform', indexAttribute: 'name')]
        private ContainerInterface $platforms,
    ) {
    }

    public function getPlatform(AIPlatforms $platform): PlatformInterface
    {
        if (!$this->isEnabled($platform)) {
            throw new \InvalidArgumentException(sprintf('AI platform "%s" is not active or does not exist.', $platform->name));
        }

        return $this->platforms->get($platform->toServiceTagName());
    }

    /**
     * Check if the given platform is active (i.e. it is registered and its settings are properly configured)
     * @param  AIPlatforms  $platform
     * @return bool
     */
    public function isEnabled(AIPlatforms $platform): bool
    {
        if (!$this->platforms->has($platform->toServiceTagName())) {
            return false;
        }

        //Check if the platform is active by calling its isActive() on the settings class
        return $this->settingsManager->get($platform->toSettingsClass())->isAIPlatformEnabled();
    }

    /**
     * Returns an array of all active platforms, indexed by their AIPlatforms enum value (e.g. AIPlatforms::OPENROUTER->value)
     * @return PlatformInterface[]
     */
    public function getEnabledPlatforms(): array
    {
        $enabled = [];
        foreach (AIPlatforms::cases() as $platform) {
            if ($this->isEnabled($platform)) {
                $enabled[$platform->value] = $this->platforms->get($platform->toServiceTagName());
            }
        }

        return $enabled;
    }
}
