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

namespace App\Form\Extension;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * The error_mapping of a submitted collection form, which maps the keys of the validated entity collection to the
 * keys of the form children.
 *
 * The validator uses the keys of the entity collection in its violation paths. These keys are not the positions of the
 * submitted elements: if an element was deleted, the entity collection has a gap at its key, while new elements are
 * appended at the end. Therefore, this mapping is resolved lazily (when the violations are mapped, after the submitted
 * data was written to the entity), by matching the elements of the entity collection with the form data by identity.
 *
 * @implements \IteratorAggregate<string, string>
 * @implements \ArrayAccess<string, string>
 * @see CollectionTypeExtension
 */
final class CollectionErrorMapping implements \IteratorAggregate, \ArrayAccess
{
    /**
     * @param  FormInterface  $form  The collection form
     * @param  array<string, string>  $fallback  The mapping to use, if the entity collection could not be determined
     */
    public function __construct(
        private readonly FormInterface $form,
        private readonly PropertyAccessorInterface $propertyAccessor,
        private readonly array $fallback,
    ) {
    }

    /**
     * @return array<string, string>
     */
    private function resolve(): array
    {
        $formData = $this->form->getData();
        $parentData = $this->form->getParent()?->getData();
        $propertyPath = $this->form->getPropertyPath();

        if (!is_iterable($formData) || !is_object($parentData) || $propertyPath === null
            || !$this->propertyAccessor->isReadable($parentData, $propertyPath)) {
            return $this->fallback;
        }

        $entityCollection = $this->propertyAccessor->getValue($parentData, $propertyPath);
        if (!is_iterable($entityCollection)) {
            return $this->fallback;
        }

        $formData = is_array($formData) ? $formData : iterator_to_array($formData);

        $mapping = [];
        foreach ($entityCollection as $entityKey => $item) {
            $formKey = array_search($item, $formData, true);
            if ($formKey !== false) {
                $mapping['['.$entityKey.']'] = (string) $formKey;
            }
        }

        return $mapping;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->resolve());
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->resolve()[$offset]);
    }

    public function offsetGet(mixed $offset): ?string
    {
        return $this->resolve()[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('The collection error mapping is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('The collection error mapping is read-only.');
    }
}
