<?php

declare(strict_types=1);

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
namespace App\DataTables\Filters\Constraints;

use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Services\Trees\NodesListBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * @template T of AbstractDBElement
 */
class EntityConstraint extends AbstractConstraint implements SerializableConstraintInterface
{
    private const ALLOWED_OPERATOR_VALUES_BASE = ['=', '!='];
    private const ALLOWED_OPERATOR_VALUES_STRUCTURAL = ['INCLUDING_CHILDREN', 'EXCLUDING_CHILDREN'];

    /**
     * @param  NodesListBuilder|null  $nodesListBuilder
     * @param  class-string<T>  $class
     * @param  string  $property
     * @param  string|null  $identifier
     * @param  T|null  $value
     * @param  string|null  $operator
     * @param  EntityManagerInterface|null  $entityManager Used by fromNormalized() to load the entity by its ID. Only
     *  needed, if the constraint is restored from its normalized form.
     */
    public function __construct(protected ?NodesListBuilder $nodesListBuilder,
        protected string $class,
        string $property,
        ?string $identifier = null,
        protected ?AbstractDBElement $value = null,
        protected ?string $operator = null,
        protected ?EntityManagerInterface $entityManager = null)
    {
        if (!$nodesListBuilder instanceof NodesListBuilder && $this->isStructural()) {
            throw new \InvalidArgumentException('NodesListBuilder must be provided for structural entities');
        }

        parent::__construct($property, $identifier);
    }

    /**
     * @var array{entityClass: class-string, ownerField: string, valueField: string, ownerIdExpression: string}|null
     */
    protected ?array $collectionRelation = null;

    /**
     * Declares that the property of this constraint lies on a joined to-many relation (e.g. the storage location of the
     * part lots of a part). As the query contains one row per element of the relation, a negated filter ("is not X")
     * would be fulfilled by any element not matching X, even if another element matches X.
     * If this is set, the negated operators exclude all owners having any element matching the value via a subquery instead.
     *
     * @param  class-string  $entityClass The class of the elements of the relation (e.g. PartLot::class)
     * @param  string  $ownerField The field of the element class pointing to the owner (e.g. "part")
     * @param  string  $valueField The field of the element class which is compared with the value (e.g. "storage_location")
     * @param  string  $ownerIdExpression The DQL expression of the owner's ID in the main query
     * @return $this
     */
    public function setCollectionRelation(string $entityClass, string $ownerField, string $valueField, string $ownerIdExpression = 'part.id'): self
    {
        $this->collectionRelation = [
            'entityClass' => $entityClass,
            'ownerField' => $ownerField,
            'valueField' => $valueField,
            'ownerIdExpression' => $ownerIdExpression,
        ];

        return $this;
    }

    public function getClass(): string
    {
        return $this->class;
    }

    public function getOperator(): ?string
    {
        return $this->operator;
    }

    public function setOperator(?string $operator): self
    {
        $this->operator = $operator;
        return $this;
    }

    /**
     * @return T|null
     */
    public function getValue(): ?AbstractDBElement
    {
        return $this->value;
    }

    /**
     * @param  AbstractDBElement|null $value
     * @phpstan-param T|null $value
     */
    public function setValue(AbstractDBElement|null $value): void
    {
        //Null means, that the element has no entity assigned (e.g. no footprint)
        if ($value !== null && !$value instanceof $this->class) {
            throw new \InvalidArgumentException('The value must be an instance of ' . $this->class);
        }

        $this->value = $value;
    }

    /**
     * Checks whether the constraints apply to a structural type or not
     * @phpstan-assert-if-true AbstractStructuralDBElement $this->value
     */
    public function isStructural(): bool
    {
        return is_subclass_of($this->class, AbstractStructuralDBElement::class);
    }

    /**
     * Returns a list of operators which are allowed with the given class.
     * @return string[]
     */
    public function getAllowedOperatorValues(): array
    {
        //Base operators are allowed for everything
        $tmp = self::ALLOWED_OPERATOR_VALUES_BASE;

        if ($this->isStructural()) {
            $tmp = [...$tmp, ...self::ALLOWED_OPERATOR_VALUES_STRUCTURAL];
        }

        return $tmp;
    }

    public function isEnabled(): bool
    {
        return $this->operator !== null && $this->operator !== '';
    }

    public function toNormalized(): array
    {
        return ['operator' => $this->operator, 'value' => $this->value?->getID()];
    }

    public function fromNormalized(array $data): void
    {
        if (!$this->entityManager instanceof EntityManagerInterface) {
            throw new \LogicException('An EntityManager must be passed to the constructor to restore an entity constraint!');
        }

        $operator = $data['operator'] ?? null;
        if (!is_string($operator) || !in_array($operator, $this->getAllowedOperatorValues(), true)) {
            throw new \InvalidArgumentException('Invalid operator in the normalized constraint!');
        }

        //A null value is valid and means, that the element has no entity assigned (e.g. no footprint)
        $id = $data['value'] ?? null;
        if ($id !== null && !is_int($id)) {
            throw new \InvalidArgumentException('The value of a normalized entity constraint must be an ID!');
        }

        $value = null;
        if ($id !== null) {
            $value = $this->entityManager->find($this->class, $id);
            if (!$value instanceof AbstractDBElement) {
                throw new \InvalidArgumentException(sprintf('The %s with the ID %d does not exist anymore!', $this->class, $id));
            }
        }

        $this->operator = $operator;
        $this->value = $value;
    }

    public function apply(QueryBuilder $queryBuilder): void
    {
        //If no value is provided then we do not apply a filter
        if (!$this->isEnabled()) {
            return;
        }

        //Ensure we have an valid operator
        if(!in_array($this->operator, $this->getAllowedOperatorValues(), true)) {
            throw new \RuntimeException('Invalid operator '. $this->operator . ' provided. Valid operators are '. implode(', ', $this->getAllowedOperatorValues()));
        }

        //We need to handle null values differently, as they can not be compared with == or !=
        if ($this->value === null) {
            if($this->operator === '=' || $this->operator === 'INCLUDING_CHILDREN') {
                $queryBuilder->andWhere(sprintf("%s IS NULL", $this->property));
                return;
            }

            if ($this->operator === '!=' || $this->operator === 'EXCLUDING_CHILDREN') {
                $queryBuilder->andWhere(sprintf("%s IS NOT NULL", $this->property));
                return;
            }

            throw new \RuntimeException('Unknown operator '. $this->operator . ' provided. Valid operators are '. implode(', ', $this->getAllowedOperatorValues()));
        }

        //For a to-many relation, a negated filter must exclude every owner having any element matching the value
        if ($this->collectionRelation !== null && ($this->operator === '!=' || $this->operator === 'EXCLUDING_CHILDREN')) {
            $this->applyCollectionExclusion($queryBuilder);
            return;
        }

        if($this->operator === '=' || $this->operator === '!=') {
            //Null values are automatically included on the != operator, so that really all values are returned that are not equal to the given value
            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, $this->operator, $this->value);
            return;
        }

        //Otherwise retrieve the children list and apply the operator to it
        if($this->isStructural()) {
            $list = $this->nodesListBuilder->getChildrenFlatList($this->value);
            //Add the element itself to the list
            $list[] = $this->value;

            if ($this->operator === 'INCLUDING_CHILDREN') {
                $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, 'IN', $list);
                return;
            }

            if ($this->operator === 'EXCLUDING_CHILDREN') {
                //Null values are automatically included on NOT IN, so that all elements that are not in the list are returned
                $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, 'NOT IN', $list);
                return;
            }
        } else {
            throw new \RuntimeException('Cannot apply operator '. $this->operator . ' to non-structural type');
        }

    }

    /**
     * Excludes all owners, which have an element in the collection relation matching the value (or its children for
     * the EXCLUDING_CHILDREN operator), using a subquery.
     */
    private function applyCollectionExclusion(QueryBuilder $queryBuilder): void
    {
        $relation = $this->collectionRelation;
        //Do not derive the alias and parameter name from the property: PartsDataTable adds the joins based on the
        //aliases occurring in the DQL, and the main query does not need the join for this constraint.
        $suffix = substr(md5($this->identifier), 0, 12);
        $alias = '_excl_' . $suffix;
        $parameter = 'excl_' . $suffix;

        //EXCLUDING_CHILDREN is only allowed for structural types (checked in apply())
        if ($this->operator === 'EXCLUDING_CHILDREN' && $this->isStructural()) {
            $list = $this->nodesListBuilder->getChildrenFlatList($this->value);
            $list[] = $this->value;
            $valueCondition = sprintf('%s.%s IN (:%s)', $alias, $relation['valueField'], $parameter);
            $queryBuilder->setParameter($parameter, $list);
        } else {
            $valueCondition = sprintf('%s.%s = :%s', $alias, $relation['valueField'], $parameter);
            $queryBuilder->setParameter($parameter, $this->value);
        }

        //The IS NOT NULL is required, as "x NOT IN (..., NULL)" is never true in SQL and would remove all results
        $queryBuilder->andWhere(sprintf('%s NOT IN (SELECT IDENTITY(%s.%s) FROM %s %s WHERE %s AND %s.%s IS NOT NULL)',
            $relation['ownerIdExpression'],
            $alias, $relation['ownerField'],
            $relation['entityClass'], $alias,
            $valueCondition,
            $alias, $relation['ownerField']
        ));
    }
}
