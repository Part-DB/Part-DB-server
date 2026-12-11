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

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Makes services non-shared that get values from the settings via %env(settings:...)% in the config files.
 *
 * Such a value is read when the service is built. In worker mode (FrankenPHP) a shared service lives as long as the
 * worker, so a changed setting would only apply after a restart. A non-shared service is built again whenever it is
 * fetched from the container, so it uses the current settings. The services that use them fetch them on demand
 * (AIPlatformRegistry through a service locator, the OAuth clients through knpu's ClientRegistry,
 * ExchangeRateUpdater through a service closure).
 */
#[Exclude]
final class SettingsDependentServicesPass implements CompilerPassInterface
{
    /** @var string[] Prefixes of the service ids of the OAuth providers and clients of the knpu OAuth2 client bundle */
    private const OAUTH_SERVICE_PREFIXES = ['knpu.oauth2.provider.', 'knpu.oauth2.client.'];

    public function process(ContainerBuilder $container): void
    {
        //AI platforms: endpoint and API key (their HTTP clients with the timeout are non-shared in services.yaml)
        foreach (array_keys($container->findTaggedServiceIds('ai.platform')) as $id) {
            $container->getDefinition($id)->setShared(false);
        }

        //Exchange rates: the API key of the Fixer provider
        foreach (['florianv_swap.builder', 'florianv_swap.swap'] as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setShared(false);
            }
        }

        //OAuth clients: client id and secret
        foreach ($container->getDefinitions() as $id => $definition) {
            foreach (self::OAUTH_SERVICE_PREFIXES as $prefix) {
                if (str_starts_with($id, $prefix)) {
                    $definition->setShared(false);
                }
            }
        }
    }
}
