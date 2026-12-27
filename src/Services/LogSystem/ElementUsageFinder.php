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
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Doctrine\ORM\Mapping\OwningSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;

/**
 * Finds out which elements refer to other elements, to check if these can be deleted without affecting anything else.
 * Unsaved changes of the elements are considered.
 */
final readonly class ElementUsageFinder
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Returns all usages of the given elements.
     *
     * @param  AbstractDBElement[]  $elements
     * @return list<array{used: AbstractDBElement, by: object|null, owned: bool}> By is the element which refers to the
     *      used one, or null if it is not loaded. It is owned, if it can not exist without the used element.
     */
    public function findUsages(array $elements): array
    {
        $result = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || count($metadata->identifier) !== 1
                //These do not prevent the deletion of an element
                || is_a($metadata->name, AbstractLogEntry::class, true) || is_a($metadata->name, AbstractAlternativeName::class, true)) {
                continue;
            }

            foreach ($metadata->associationMappings as $field => $mapping) {
                //Inherited associations are already checked with the parent class
                if (isset($mapping->inherited) || (!$mapping instanceof ToOneOwningSideMapping && !$mapping instanceof ManyToManyOwningSideMapping)) {
                    continue;
                }

                $targets = [];
                foreach ($elements as $element) {
                    if (is_a($element, $mapping->targetEntity)) {
                        $targets[$element->getID()] = $element;
                    }
                }
                if ($targets !== []) {
                    array_push($result, ...$this->findUsagesByField($metadata, $field, $targets));
                }
            }
        }

        return $result;
    }

    /**
     * @param  ClassMetadata<object>  $metadata
     * @param  array<int, AbstractDBElement>  $targets The used elements by their ID
     * @return list<array{used: AbstractDBElement, by: object|null, owned: bool}>
     */
    private function findUsagesByField(ClassMetadata $metadata, string $field, array $targets): array
    {
        //Only load the IDs, as there could be many elements
        $rows = $this->em->createQueryBuilder()
            ->select('e.'.$metadata->identifier[0].' AS id', 'target.id AS target_id')
            ->from($metadata->name, 'e')
            ->join('e.'.$field, 'target')
            ->where('target.id IN (:ids)')
            ->setParameter('ids', array_keys($targets))
            ->getQuery()
            ->getScalarResult();

        $result = [];
        foreach ($rows as ['id' => $id, 'target_id' => $target_id]) {
            $target = $targets[$target_id];
            $user = $this->em->getUnitOfWork()->tryGetById($id, $metadata->rootEntityName) ?: null;
            if ($user !== null && !$this->em->isUninitializedObject($user)) {
                //The association could have been changed by the operation
                $value = $metadata->getFieldValue($user, $field);
                if ($value instanceof Collection ? !$value->contains($target) : $value !== $target) {
                    continue;
                }
            }

            $result[] = ['used' => $target, 'by' => $user, 'owned' => $this->isOwned($metadata, $field, $target)];
        }

        return $result;
    }

    /**
     * @param  ClassMetadata<object>  $metadata
     */
    private function isOwned(ClassMetadata $metadata, string $field, AbstractDBElement $target): bool
    {
        $owning = $metadata->getAssociationMapping($field);
        $inverse = $owning instanceof OwningSideMapping ? $owning->inversedBy : null;
        $target_metadata = $this->em->getClassMetadata($target::class);
        if ($inverse === null || !$target_metadata->hasAssociation($inverse)) {
            return false;
        }
        $mapping = $target_metadata->getAssociationMapping($inverse);

        return $mapping instanceof OneToManyAssociationMapping && $mapping->orphanRemoval;
    }
}
