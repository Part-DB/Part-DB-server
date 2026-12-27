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

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Services\ElementTypeNameGenerator;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

/**
 * Lists the changes an undo operation made to the elements, before they are saved, to show them to the user.
 * @see \App\Tests\Controller\LogUndoPreviewTest
 */
final readonly class UndoChangeCollector
{
    public function __construct(
        private EntityManagerInterface $em,
        private LogDataFormatter $dataFormatter,
        private ElementTypeNameGenerator $elementTypeNameGenerator,
    ) {
    }

    /**
     * Returns the unsaved changes of all loaded elements. Undeleted and removed elements are not included.
     *
     * @param  AbstractLogEntry  $entry The log entry that is undone
     * @param  string[]  $conflicts The fields of the target element, that were changed again after the entry
     * @return list<array{label: string, changes: list<array{field: string, before: string, after: string, conflict: bool}>}>
     */
    public function getChanges(AbstractLogEntry $entry, RevertContext $context, array $conflicts): array
    {
        $uow = $this->em->getUnitOfWork();
        $uow->computeChangeSets();

        $new = [...$context->getAllUndeleted(), ...$context->getRemoved()];
        $result = [];
        foreach ($uow->getIdentityMap() as $elements) {
            foreach ($elements as $element) {
                if (!$element instanceof AbstractDBElement || $element instanceof AbstractLogEntry || in_array($element, $new, true)
                    || $this->em->isUninitializedObject($element)) {
                    continue;
                }

                $is_target = $element->getID() === $entry->getTargetID() && is_a($element, (string) $entry->getTargetClass());
                $changes = [];
                foreach ([...$uow->getEntityChangeSet($element), ...$this->getNameListChanges($element)] as $field => $change) {
                    //Changed collections are not relevant, as the undeleted and removed elements are listed separately
                    if ($field === 'lastModified' || !is_array($change)) {
                        continue;
                    }
                    $before = $this->formatValue($change[0], $entry, $field);
                    $after = $this->formatValue($change[1], $entry, $field);
                    if ($before !== $after) {
                        $changes[] = ['field' => $field, 'before' => $before, 'after' => $after,
                            'conflict' => $is_target && in_array($field, $conflicts, true)];
                    }
                }

                if ($changes !== []) {
                    $result[] = ['label' => $this->formatLabel($element), 'changes' => $changes];
                }
            }
        }

        return $result;
    }

    /**
     * Tags and alternative names are elements of their own, but are logged like a field containing their names.
     * @return array<string, array{string, string}>
     */
    private function getNameListChanges(AbstractDBElement $element): array
    {
        $result = [];
        $metadata = $this->em->getClassMetadata($element::class);
        foreach (['tagEntities' => 'tags', 'alternative_names' => 'alternative_names'] as $association => $field) {
            $collection = $metadata->hasAssociation($association) ? $metadata->getFieldValue($element, $association) : null;
            if ($collection instanceof PersistentCollection && $collection->isDirty()) {
                $names = static function (array $elements): string {
                    $names = array_map(static fn(object $e): string => (string) $e->getName(), $elements);
                    natcasesort($names);
                    return implode(', ', $names);
                };
                $result[$field] = [$names($collection->getSnapshot()), $names($collection->toArray())];
            }
        }

        return $result;
    }

    private function formatValue(mixed $value, AbstractLogEntry $entry, string $field): string
    {
        if ($value instanceof AbstractDBElement) {
            return $this->formatLabel($value);
        }
        if ($value instanceof BigDecimal) {
            $value = (string) $value->strippedOfTrailingZeros();
        } elseif ($value instanceof \BackedEnum) {
            $value = $value->value;
        } elseif (is_object($value)) {
            //Bring it to the same form, as it is saved in the log
            $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }

        return $this->dataFormatter->formatData($value, $entry, $field);
    }

    private function formatLabel(AbstractDBElement $element): string
    {
        return $this->elementTypeNameGenerator->formatLabelHTMLForEntity($element);
    }
}
