<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Services\Attachments;

use App\Entity\Attachments\Attachment;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts attachment list queries to attachments of elements the current user is allowed to read.
 * The AttachmentVoter only protects single objects, so list queries have to be restricted explicitly.
 */
final readonly class ReadableAttachmentRestrictor
{
    public function __construct(private Security $security)
    {
    }

    /**
     * Returns the attachment classes whose owner type the current user may read.
     * @return class-string<Attachment>[]
     */
    public function getReadableAttachmentClasses(): array
    {
        $classes = [];
        foreach (array_unique(array_values(Attachment::ORM_DISCRIMINATOR_MAP)) as $class) {
            if ($this->security->isGranted('read', $class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * Adds a condition to the given query builder, so that only readable attachments are returned.
     * If all attachment types are readable, the query is not modified.
     */
    public function restrict(QueryBuilder $builder, string $alias): void
    {
        $all = array_unique(array_values(Attachment::ORM_DISCRIMINATOR_MAP));
        $readable = $this->getReadableAttachmentClasses();

        if (count($readable) === count($all)) {
            return;
        }

        if ($readable === []) {
            $builder->andWhere('1 = 0');
            return;
        }

        $conditions = array_values(array_map(
            static fn (string $class): string => $alias.' INSTANCE OF '.$class,
            $readable
        ));
        $builder->andWhere($builder->expr()->orX(...$conditions));
    }
}
