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
     * @return list<array{label: string, changes: list<array{field: string, before: string, after: string, hash: string, conflict: bool}>}>
     */
    public function getChanges(AbstractLogEntry $entry, RevertContext $context, array $conflicts): array
    {
        $uow = $this->em->getUnitOfWork();
        $uow->computeChangeSets();

        $new = [...$context->getAllUndeleted(), ...$context->getRemoved()];
        $result = [];
        foreach ($uow->getIdentityMap() as $elements) {
            //The database returns the elements in any order, but the preview must always be the same
            ksort($elements, SORT_NATURAL);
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
                    //Long texts are shortened for display, so the difference could be missing in the formatted values
                    $is_text = is_string($change[0]) && is_string($change[1]);
                    if ($is_text && $before === $after && $change[0] !== $change[1]) {
                        [$before, $after] = array_map(fn(string $text): string => $this->formatValue($text, $entry, $field),
                            $this->removeCommonStart($change[0], $change[1]));
                    }
                    if ($is_text ? $change[0] !== $change[1] : $before !== $after) {
                        $changes[] = ['field' => $field, 'before' => $before, 'after' => $after,
                            'hash' => $is_text ? hash('sha256', serialize($change)) : '',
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
     * Shortens the texts, so that they start shortly before their first difference.
     * @return array{string, string}
     */
    private function removeCommonStart(string $a, string $b): array
    {
        $start = max(0, strspn($a ^ $b, "\0") - 50);

        return $start === 0 ? [$a, $b] : ['…'.mb_strcut($a, $start), '…'.mb_strcut($b, $start)];
    }

    /**
     * Tags and alternative names are elements of their own, but are logged like a field containing their names.
     * @return array<string, array{string, string}>
     */
    private function getNameListChanges(AbstractDBElement $element): array
    {
        $result = [];
        $metadata = $this->em->getClassMetadata($element::class);
        $tags = $metadata->hasAssociation('tagEntities') ? $metadata->getFieldValue($element, 'tagEntities') : null;
        if ($tags instanceof PersistentCollection && $tags->isDirty()) {
            $names = static function (array $elements): string {
                $names = array_map(static fn(object $e): string => (string) $e->getName(), $elements);
                natcasesort($names);
                return implode(', ', $names);
            };
            $result['tags'] = [$names($tags->getSnapshot()), $names($tags->toArray())];
        }

        $alternative_names = $metadata->hasAssociation('alternative_names') ? $metadata->getFieldValue($element, 'alternative_names') : null;
        if ($alternative_names instanceof PersistentCollection && $alternative_names->isInitialized()) {
            //The order of alternative names is relevant, and can be changed without changing the collection
            $uow = $this->em->getUnitOfWork();
            $names = static function (array $elements, \Closure $index): string {
                usort($elements, static fn(AbstractAlternativeName $a, AbstractAlternativeName $b): int => $index($a) <=> $index($b));
                return implode(', ', array_map(static fn(AbstractAlternativeName $e): string => $e->getName(), $elements));
            };
            $before = $names($alternative_names->getSnapshot(),
                static fn(AbstractAlternativeName $e): int => $uow->getEntityChangeSet($e)['sort_index'][0] ?? $e->getSortIndex());
            $after = $names($alternative_names->toArray(), static fn(AbstractAlternativeName $e): int => $e->getSortIndex());
            if ($before !== $after) {
                $result['alternative_names'] = [$before, $after];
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
