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

use Doctrine\ORM\QueryBuilder;

trait FilterTrait
{

    protected bool $useHaving = false;
    protected static int $parameterCounter = 0;

    public function useHaving($value = true): static
    {
        $this->useHaving = $value;
        return $this;
    }

    /**
     * Checks if the given input is an aggregateFunction like COUNT(part.partsLot) or so
     */
    protected function isAggregateFunctionString(string $input): bool
    {
        return preg_match('/^[a-zA-Z]+\(.*\)$/', $input) === 1;
    }

    /**
     * Generates a parameter identifier that can be used for the given property. It gives random results, to be unique, so you have to cache it.
     */
    protected function generateParameterIdentifier(string $property): string
    {
        //Replace all special characters with underscores
        $property = preg_replace('/\W/', '_', $property);
        return $property . '_' . (self::$parameterCounter++) . '_';
    }

    /**
     * Resets the parameter counter, so the next call to generateParameterIdentifier will start from 0 again.
     * This should be done before initializing a new set of filters to a fresh query builder, to ensure that the parameter
     * identifiers are deterministic so that they are cacheable.
     * @return void
     */
    public static function resetParameterCounter(): void
    {
        self::$parameterCounter = 0;
    }

    /**
     * Adds a simple constraint in the form of (property OPERATOR value) (e.g. "part.name = :name") to the given query builder.
     * @param  QueryBuilder  $queryBuilder The query builder to add the constraint to
     * @param  string  $property The property to compare
     * @param  string  $parameterIdentifier The identifier for the parameter
     * @param  string  $comparison_operator The comparison operator to use
     * @param  mixed  $value The value to compare to
     * @param  bool  $include_null If true, the result of this constraint will also include null values of this property (useful for exclusion filters).
     * This is always done for the negating operators != and NOT IN, as a null value is never equal to (or in) the given value(s),
     * but SQL would otherwise exclude these rows (as any comparison with NULL is never true).
     */
    protected function addSimpleAndConstraint(QueryBuilder $queryBuilder, string $property, string $parameterIdentifier, string $comparison_operator, mixed $value, bool $include_null = false): void
    {
        //The DQL parser only knows <> after a subquery and does not support IS NULL on subqueries. The null check is not
        //needed there, as the subqueries used as property (counts and sums) are never null.
        if ($comparison_operator === '!=' && preg_match('/\(\s*SELECT\s/', $property) === 1) {
            $comparison_operator = '<>';
        }

        if ($comparison_operator === 'IN' || $comparison_operator === 'NOT IN') {
            $expression = sprintf("%s %s (:%s)", $property, $comparison_operator, $parameterIdentifier);
        } elseif (is_float($value)) {
            //PDO has no float parameter type, so floats are bound as strings. SQLite compares a string parameter
            //against expressions without type affinity (like subqueries) as text, which gives wrong results.
            //Adding 0.0 forces a numeric comparison on all database platforms.
            $expression = sprintf("%s %s (:%s + 0.0)", $property, $comparison_operator, $parameterIdentifier);
        } else {
            $expression = sprintf("%s %s :%s", $property, $comparison_operator, $parameterIdentifier);
        }

        if ($include_null || $comparison_operator === '!=' || $comparison_operator === 'NOT IN') {
            $expression = sprintf("(%s OR %s IS NULL)", $expression, $property);
        }

        if($this->useHaving || $this->isAggregateFunctionString($property)) { //If the property is an aggregate function, we have to use the "having" instead of the "where"
            $queryBuilder->andHaving($expression);
        } else {
            $queryBuilder->andWhere($expression);
        }

        $queryBuilder->setParameter($parameterIdentifier, $value);
    }
}
