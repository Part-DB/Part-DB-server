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

namespace App\Services\EntitySystem;

use App\Entity\Attribute\EntityConfig;
use App\Services\ElementTypes;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Discovers all Doctrine entity classes annotated with #[EntityConfig] and provides
 * read-only access to their generic metadata (route base, attachment class, parameter class).
 *
 * Attachment and parameter classes are auto-detected from the Doctrine association metadata
 * (fields named 'attachments' and 'parameters') rather than being declared in the attribute.
 *
 * Discovery is cached in the system cache pool (cleared with cache:clear) and in memory within
 * a single request, so reflection runs at most once per request and rarely across requests.
 *
 * @see EntityConfig
 */
#[Autoconfigure(public: true)]
class EntityConfigRegistry
{
    private const CACHE_KEY = 'entity_config_classes';

    /** @var array<class-string, EntityConfigData>|null */
    private ?array $configs = null;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        #[Autowire(service: 'cache.system')]
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @param class-string $entityClass
     * @throws \InvalidArgumentException if the entity has no #[EntityConfig] attribute
     */
    public function getConfig(string $entityClass): EntityConfigData
    {
        return $this->getAllConfigs()[$entityClass]
            ?? throw new \InvalidArgumentException(sprintf(
                'Entity class "%s" has no #[EntityConfig] attribute.',
                $entityClass
            ));
    }

    public function hasConfig(string $entityClass): bool
    {
        return isset($this->getAllConfigs()[$entityClass]);
    }

    /**
     * Returns the config of the entity whose attachments are of the given class (or a subclass of it), or null if none matches.
     */
    public function findConfigByAttachmentClass(string $attachmentClass): ?EntityConfigData
    {
        foreach ($this->getAllConfigs() as $config) {
            if ($config->getAttachmentClass() !== null && is_a($attachmentClass, $config->getAttachmentClass(), true)) {
                return $config;
            }
        }

        return null;
    }

    /**
     * Returns the config of the entity whose parameters are of the given class (or a subclass of it), or null if none matches.
     */
    public function findConfigByParameterClass(string $parameterClass): ?EntityConfigData
    {
        foreach ($this->getAllConfigs() as $config) {
            if ($config->getParameterClass() !== null && is_a($parameterClass, $config->getParameterClass(), true)) {
                return $config;
            }
        }

        return null;
    }

    /**
     * Returns the config of the entity with the given element type, or null if that element type has no #[EntityConfig].
     */
    public function findConfigByElementType(ElementTypes $elementType): ?EntityConfigData
    {
        foreach ($this->getAllConfigs() as $config) {
            if ($config->getElementType() === $elementType) {
                return $config;
            }
        }

        return null;
    }

    /**
     * @throws \InvalidArgumentException if the element type has no #[EntityConfig]
     */
    public function getConfigByElementType(ElementTypes $elementType): EntityConfigData
    {
        return $this->findConfigByElementType($elementType)
            ?? throw new \InvalidArgumentException(sprintf(
                'Element type "%s" has no #[EntityConfig] attribute.',
                $elementType->value
            ));
    }

    public function findConfigByRouteBase(string $routeBase): ?EntityConfigData
    {
        foreach ($this->getAllConfigs() as $config) {
            if ($config->getRouteBase() === $routeBase) {
                return $config;
            }
        }

        return null;
    }

    /**
     * Resolves an abstract attachment or parameter class to the concrete class used by the given owner entity.
     * E.g. (Part::class, Attachment::class) → PartAttachment::class. Non-abstract classes are returned unchanged.
     *
     * @param class-string $ownerClass
     * @param class-string $class
     * @return class-string
     * @throws \InvalidArgumentException if the class can not be resolved for the given owner
     */
    public function resolveConcreteClass(string $ownerClass, string $class): string
    {
        if (!(new \ReflectionClass($class))->isAbstract()) {
            return $class;
        }

        $config = $this->hasConfig($ownerClass) ? $this->getConfig($ownerClass) : null;
        $candidates = [$config?->getAttachmentClass(), $config?->getParameterClass()];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && is_a($candidate, $class, true)) {
                return $candidate;
            }
        }

        throw new \InvalidArgumentException(sprintf(
            'Can not resolve abstract class "%s" to a concrete class for owner "%s".',
            $class,
            $ownerClass
        ));
    }

    /**
     * @return array<class-string, EntityConfigData>
     */
    public function getAllConfigs(): array
    {
        if ($this->configs !== null) {
            return $this->configs;
        }

        /** @var string[] $entityClasses */
        $entityClasses = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            return $this->discoverEntityClasses();
        });

        $em = $this->doctrine->getManager();
        $this->configs = [];
        foreach ($entityClasses as $class) {
            /** @var ClassMetadata $metadata */
            $metadata = $em->getMetadataFactory()->getMetadataFor($class);
            $this->configs[$class] = $this->buildConfig($class, $metadata);
        }

        return $this->configs;
    }

    private function buildConfig(string $class, ClassMetadata $metadata): EntityConfigData
    {
        $ref = new \ReflectionClass($class);
        $attrs = $ref->getAttributes(EntityConfig::class);
        /** @var EntityConfig $attr */
        $attr = $attrs[0]->newInstance();

        /** @var class-string<\App\Entity\Attachments\Attachment>|null $attachmentClass */
        $attachmentClass = $metadata->hasAssociation('attachments')
            ? $metadata->getAssociationTargetClass('attachments')
            : null;

        /** @var class-string<\App\Entity\Parameters\AbstractParameter>|null $parameterClass */
        $parameterClass = $metadata->hasAssociation('parameters')
            ? $metadata->getAssociationTargetClass('parameters')
            : null;

        return new EntityConfigData($attr, $class, $attachmentClass, $parameterClass);
    }

    /**
     * @return string[]
     */
    private function discoverEntityClasses(): array
    {
        $classes = [];
        $em = $this->doctrine->getManager();

        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            /** @var class-string $class */
            $class = $metadata->getName();

            if (!empty((new \ReflectionClass($class))->getAttributes(EntityConfig::class))) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
