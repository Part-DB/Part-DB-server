<?php
/**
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

declare(strict_types=1);
namespace App\ApiPlatform;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ParameterNotFound;
use Doctrine\ORM\QueryBuilder;

/**
 * Rejects invalid values for the number and date filters with status 400. The filters of API Platform ignore them, so that a
 * client with a typo in its filter would get all elements.
 * Empty values (e.g. ?mass[gt]=) are still ignored, as they are sent by forms with fields which are not filled out.
 */
final readonly class InvalidFilterValuesExtension implements QueryCollectionExtensionInterface
{
    private const NUMBER_OPERATORS = ['gt', 'gte', 'lt', 'lte', 'ne', ComparisonFilter::OPERATOR_BETWEEN];
    private const DATE_OPERATORS = [DateFilter::PARAMETER_BEFORE, DateFilter::PARAMETER_STRICTLY_BEFORE, DateFilter::PARAMETER_AFTER, DateFilter::PARAMETER_STRICTLY_AFTER];

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        foreach ($operation?->getParameters() ?? [] as $parameter) {
            $value = $parameter->getValue();
            if ($value === null || $value === '' || $value instanceof ParameterNotFound) {
                continue;
            }

            $filter = $parameter->getFilter();
            if ($filter instanceof ComparisonFilter) {
                $this->check($parameter->getKey(), $value, self::NUMBER_OPERATORS, $this->isValidNumber(...));
            } elseif ($filter instanceof DateFilter) {
                $this->check($parameter->getKey(), $value, self::DATE_OPERATORS, $this->isValidDate(...));
            }
        }
    }

    /**
     * @param string[] $operators
     * @param \Closure(string, string): bool $isValid Called with the value and the operator
     */
    private function check(string $key, mixed $values, array $operators, \Closure $isValid): void
    {
        if (!is_array($values)) {
            throw new InvalidArgumentException(sprintf('The filter "%1$s" needs an operator, e.g. "%1$s[%2$s]". Possible operators are: %3$s.', $key, $operators[0], implode(', ', $operators)));
        }

        foreach ($values as $operator => $value) {
            if (!in_array($operator, $operators, true)) {
                throw new InvalidArgumentException(sprintf('Unknown operator "%s" for the filter "%s". Possible operators are: %s.', $operator, $key, implode(', ', $operators)));
            }
            if ($value === '' || $value === null) {
                continue;
            }
            if (!is_scalar($value) || !$isValid((string) $value, $operator)) {
                throw new InvalidArgumentException(sprintf('The value of the filter "%s[%s]" is invalid.', $key, $operator));
            }
        }
    }

    private function isValidNumber(string $value, string $operator): bool
    {
        $numbers = $operator === ComparisonFilter::OPERATOR_BETWEEN ? explode('..', $value, 2) : [$value];
        if ($operator === ComparisonFilter::OPERATOR_BETWEEN && count($numbers) !== 2) {
            return false;
        }

        return array_all($numbers, static fn (string $number): bool => is_numeric($number) && is_finite((float) $number));
    }

    private function isValidDate(string $value): bool
    {
        try {
            new \DateTimeImmutable($value);
        } catch (\Exception) {
            return false;
        }

        return true;
    }
}
