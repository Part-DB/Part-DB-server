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
 * Gives every user of the serializer's attribute loader its own instance.
 *
 * The loader remembers the #[DiscriminatorMapType] types of a class until all loaders of the chain have run. While the
 * serializer cache is warmed up, API Platform's PropertyMetadataLoader loads the metadata of the same class again in
 * between. With a shared loader, this nested call drops the remembered types, and the cache warmup fails with
 * "Discriminator map for ... cannot be empty".
 */
#[Exclude]
final class SerializerAttributeLoaderPass implements CompilerPassInterface
{
    private const LOADER_ID = 'serializer.mapping.attribute_loader';

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::LOADER_ID)) {
            $container->getDefinition(self::LOADER_ID)->setShared(false);
        }
    }
}
