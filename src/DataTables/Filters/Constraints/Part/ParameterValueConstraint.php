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
namespace App\DataTables\Filters\Constraints\Part;

use App\DataTables\Filters\Constraints\NumberConstraint;
use Doctrine\ORM\QueryBuilder;

class ParameterValueConstraint extends NumberConstraint
{
     protected const ALLOWED_OPERATOR_VALUES = ['=', '!=', '<', '>', '<=', '>=', 'BETWEEN',
        //Additional operators
        'IN_RANGE', 'NOT_IN_RANGE', 'GREATER_THAN_RANGE', 'GREATER_EQUAL_RANGE', 'LESS_THAN_RANGE', 'LESS_EQUAL_RANGE', 'RANGE_IN_RANGE', 'RANGE_INTERSECT_RANGE'];

    /**
     * @param  string  $alias The alias which is used in the sub query of ParameterConstraint
     */
    public function __construct(protected string $alias) {
        parent::__construct($alias . '.value_typical');
    }

    public function apply(QueryBuilder $queryBuilder): void
    {
        //Skip if not enabled
        if(!$this->isEnabled()) {
            return;
        }

        $paramName1 = $this->generateParameterIdentifier('value1');
        $paramName2 = $this->generateParameterIdentifier('value2');

        //The typical value lies somewhere inside the range, so it says nothing about the ends of it. It can only be used
        //instead of the range, if the parameter has no min and max value.
        $typicalOnly = "{$this->alias}.value_min IS NULL AND {$this->alias}.value_max IS NULL";

        if ($this->operator === 'IN_RANGE') {

            $queryBuilder->andWhere(
                "({$this->alias}.value_min <= :{$paramName1} AND {$this->alias}.value_max >= :{$paramName1}) OR
                ({$this->alias}.value_typical = :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        if ($this->operator === 'NOT_IN_RANGE') {

            $queryBuilder->andWhere(
                //A parameter without min and max value is only compared using its typical value (it must have one, though)
                "({$this->alias}.value_min > :{$paramName1} OR {$this->alias}.value_max < :{$paramName1}
                    OR ({$this->alias}.value_min IS NULL AND {$this->alias}.value_max IS NULL AND {$this->alias}.value_typical IS NOT NULL)) AND
                ({$this->alias}.value_typical IS NULL OR {$this->alias}.value_typical != :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        if ($this->operator === 'GREATER_THAN_RANGE') {
            $queryBuilder->andWhere(
                "{$this->alias}.value_max < :{$paramName1} OR ({$typicalOnly} AND {$this->alias}.value_typical < :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        if ($this->operator === 'GREATER_EQUAL_RANGE') {
            $queryBuilder->andWhere(
                "{$this->alias}.value_max <= :{$paramName1} OR ({$typicalOnly} AND {$this->alias}.value_typical <= :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        if ($this->operator === 'LESS_THAN_RANGE') {
            $queryBuilder->andWhere(
                "{$this->alias}.value_min > :{$paramName1} OR ({$typicalOnly} AND {$this->alias}.value_typical > :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        if ($this->operator === 'LESS_EQUAL_RANGE') {
            $queryBuilder->andWhere(
                "{$this->alias}.value_min >= :{$paramName1} OR ({$typicalOnly} AND {$this->alias}.value_typical >= :{$paramName1})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);

            return;
        }

        // This operator means the constraint range must lie completely within the parameter value range
        if ($this->operator === 'RANGE_IN_RANGE') {
            $queryBuilder->andWhere(
                "({$this->alias}.value_min <= :{$paramName1} AND {$this->alias}.value_max >= :{$paramName2}) OR
                ({$typicalOnly} AND {$this->alias}.value_typical >= :{$paramName1} AND {$this->alias}.value_typical <= :{$paramName2})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);
            $queryBuilder->setParameter($paramName2, $this->value2);

            return;
        }

        if ($this->operator === 'RANGE_INTERSECT_RANGE') {
            $queryBuilder->andWhere(
                //A missing min or max is treated as an open end of the range
                "(({$this->alias}.value_min IS NOT NULL OR {$this->alias}.value_max IS NOT NULL) AND
                ({$this->alias}.value_min IS NULL OR {$this->alias}.value_min <= :{$paramName2}) AND
                ({$this->alias}.value_max IS NULL OR {$this->alias}.value_max >= :{$paramName1})) OR
                ({$this->alias}.value_typical >= :{$paramName1} AND {$this->alias}.value_typical <= :{$paramName2})"
            );

            $queryBuilder->setParameter($paramName1, $this->value1);
            $queryBuilder->setParameter($paramName2, $this->value2);

            return;
        }


        //For all other cases use the default implementation
        parent::apply($queryBuilder);
    }
}
