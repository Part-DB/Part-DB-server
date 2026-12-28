<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\ApiPlatform\Filter;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Services\Trees\NodesListBuilder;
use Doctrine\ORM\EntityManagerInterface;

readonly class EntityFilterHelper
{
    /** The description of the filter format for the API documentation */
    public const DESCRIPTION = 'Filter using a comma separated list of element IDs. Use + to include all direct children and ++ to include all children recursively.';

    public function __construct(
        private NodesListBuilder $nodesListBuilder,
        private EntityManagerInterface $entityManager)
    {

    }

    /**
     * Returns the elements for a comma separated list of IDs, see DESCRIPTION for the format.
     *
     * @param mixed $value The value of the query parameter. This is an array, if it was passed like ?category[]=1
     * @throws InvalidArgumentException if the value is not a string (answered with status 400)
     */
    public function valueToEntityArray(mixed $value, string $target_class): array
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('The value of an entity filter must be a comma separated list of element IDs.');
        }

        //Convert value to IDs:
        $elements = [];

        //Split the given value by comm
        foreach (explode(',', $value) as $id) {
            $id = trim($id);
            if ($id === '') {
                continue;
            }
            if (preg_match('/^-?\d+\s*\+{0,2}$/D', $id) !== 1) {
                throw new InvalidArgumentException(sprintf('"%s" is not a valid element ID.', $id));
            }

            //Check if the given value ends with a plus, then we want to include all direct children
            $include_children = false;
            $include_recursive = false;
            if (str_ends_with($id, '++')) { //Plus Plus means include all children recursively
                $id = substr($id, 0, -2);
                $include_recursive = true;
            } elseif (str_ends_with($id, '+')) {
                $id = substr($id, 0, -1);
                $include_children = true;
            }

            //No element can have such an ID, and databases reject it as out of range
            if (abs((int) $id) > 2147483647) {
                continue;
            }

            //A (shallow) reference is enough for the element itself, but its children can only be determined if it exists
            $element = $include_children || $include_recursive
                ? $this->entityManager->find($target_class, (int) $id)
                : $this->entityManager->getReference($target_class, (int) $id);
            if ($element === null) {
                continue;
            }
            $elements[] = $element;

            //If $element is not structural we are done
            if (!is_a($element, AbstractStructuralDBElement::class)) {
                continue;
            }

            //Get the recursive list of children
            if ($include_recursive) {
                $elements = array_merge($elements, $this->nodesListBuilder->getChildrenFlatList($element));
            } elseif ($include_children) {
                $elements = array_merge($elements, $element->getChildren()->toArray());
            }
        }

        return $elements;
    }
}
