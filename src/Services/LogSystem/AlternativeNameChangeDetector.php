<?php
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

declare(strict_types=1);

namespace App\Services\LogSystem;

use App\Entity\AlternativeNames\AbstractAlternativeName;
use App\Entity\Base\AbstractStructuralDBElement;
use Doctrine\ORM\UnitOfWork;

/**
 * Alternative names are entities of their own, but are logged like a field of the element they belong to.
 * This finds the elements whose alternative names are changed by the current flush.
 */
final class AlternativeNameChangeDetector
{
    /**
     * @return list<array{element: AbstractStructuralDBElement, old: string[], new: string[]}> The elements with changed
     *     names, and their names before and after the flush. New elements are not contained, as they are logged as created.
     */
    public function getChanges(UnitOfWork $uow): array
    {
        $elements = $deleted = [];
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates(), $uow->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $name) {
                $element = $name instanceof AbstractAlternativeName ? $name->getElement() : null;
                if ($element instanceof AbstractStructuralDBElement && !$uow->isScheduledForInsert($element)) {
                    $elements[spl_object_id($element)] = $element;
                    if ($uow->isScheduledForDelete($name)) {
                        $deleted[spl_object_id($element)][] = $name;
                    }
                }
            }
        }

        $result = [];
        foreach ($elements as $id => $element) {
            $new = $old = [];
            foreach ($element->getAlternativeNameEntities() as $name) {
                $new[] = [$name->getSortIndex(), $name->getName()];
                if (!$uow->isScheduledForInsert($name)) {
                    $changes = $uow->getEntityChangeSet($name);
                    $old[] = [
                        isset($changes['sort_index']) ? $changes['sort_index'][0] : $name->getSortIndex(),
                        isset($changes['name']) ? $changes['name'][0] : $name->getName(),
                    ];
                }
            }
            foreach ($deleted[$id] ?? [] as $name) {
                $old[] = [$name->getSortIndex(), $name->getName()];
            }
            $result[] = ['element' => $element, 'old' => $this->sort($old), 'new' => $this->sort($new)];
        }

        return $result;
    }

    /**
     * @param  list<array{int, string}>  $names The sort indices and the names
     * @return string[]
     */
    private function sort(array $names): array
    {
        usort($names, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($names, 1);
    }
}
