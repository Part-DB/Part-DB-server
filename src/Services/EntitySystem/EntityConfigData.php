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

/**
 * Read-only value object wrapping a resolved #[EntityConfig] attribute for a given entity class,
 * enriched with attachment and parameter classes derived from Doctrine association metadata.
 */
final class EntityConfigData
{
    public function __construct(
        private readonly EntityConfig $attr,
        private readonly string $entityClass,
        /**
         * Detected from the Doctrine 'attachments' association, or null if none exists.
         * @var class-string<\App\Entity\Attachments\Attachment>|null
         */
        private readonly ?string $attachmentClass,
        /**
         * Detected from the Doctrine 'parameters' association, or null if none exists.
         * @var class-string<\App\Entity\Parameters\AbstractParameter>|null
         */
        private readonly ?string $parameterClass,
    ) {
    }

    /** @return class-string */
    public function getEntityClass(): string
    {
        return $this->entityClass;
    }

    /**
     * Returns the element type corresponding to the entity class of this config.
     * @throws \App\Exceptions\EntityNotSupportedException if the entity class has no element type
     */
    public function getElementType(): ElementTypes
    {
        return ElementTypes::fromClass($this->entityClass);
    }

    public function getRouteBase(): string
    {
        return $this->attr->routeBase;
    }

    /** Returns the Font Awesome icon class (e.g. 'fa-tag') for this entity type, or null if none is defined. */
    public function getIcon(): ?string
    {
        return $this->attr->icon;
    }

    /** Returns the folder name, in which uploaded attachments of this entity are stored. */
    public function getAttachmentFolder(): string
    {
        return $this->attr->attachmentFolder ?? $this->attr->routeBase;
    }

    /** @return class-string<\App\Entity\Attachments\Attachment>|null */
    public function getAttachmentClass(): ?string
    {
        return $this->attachmentClass;
    }

    /** @return class-string<\App\Entity\Parameters\AbstractParameter>|null */
    public function getParameterClass(): ?string
    {
        return $this->parameterClass;
    }

    public function hasAttachments(): bool
    {
        return $this->attachmentClass !== null;
    }

    public function hasParameters(): bool
    {
        return $this->parameterClass !== null;
    }
}
