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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

class ChoiceConstraint extends AbstractConstraint implements SerializableConstraintInterface
{
    use NormalizationHelperTrait;

    final public const ALLOWED_OPERATOR_VALUES = ['ANY', 'NONE'];

    /**
     * @var array<string|int|\BackedEnum> The values to compare to (enum cases for constraints with an enum class)
     */
    protected array $value = [];

    /**
     * @var string The operator to use
     */
    protected string $operator = "";

    /**
     * @return array<string|int|\BackedEnum>
     */
    public function getValue(): array
    {
        return $this->value;
    }

    /**
     * @param  array<string|int|\BackedEnum>  $value
     */
    public function setValue(array $value): self
    {
        $this->value = $value;
        return $this;
    }

    public function getOperator(): string
    {
        return $this->operator;
    }

    public function setOperator(string $operator): self
    {
        $this->operator = $operator;
        return $this;
    }



    /**
     * Returns the class of the enum, whose cases are the values of this constraint, or null if the values are strings
     * or integers. The normalized form of the constraint contains the backing values of the cases.
     * @return class-string<\BackedEnum>|null
     */
    protected function getEnumClass(): ?string
    {
        return null;
    }

    public function toNormalized(): array
    {
        return [
            'operator' => $this->operator,
            'value' => array_values(array_map(static fn($value) => $value instanceof \BackedEnum ? $value->value : $value, $this->value)),
        ];
    }

    public function fromNormalized(array $data, EntityManagerInterface $entityManager): void
    {
        $operator = self::readNormalizedOperator($data, self::ALLOWED_OPERATOR_VALUES);
        $values = $data['value'] ?? [];
        if (!is_array($values)) {
            throw new \InvalidArgumentException('The value of a normalized choice constraint must be a list!');
        }

        $enumClass = $this->getEnumClass();
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException('The values of a normalized choice constraint must be strings or integers!');
            }
            if ($enumClass !== null) {
                $value = $enumClass::tryFrom($value)
                    ?? throw new \InvalidArgumentException(sprintf('"%s" is no value of the enum %s!', $value, $enumClass));
            }
            $result[] = $value;
        }

        $this->operator = $operator;
        $this->value = $result;
    }

    public function isEnabled(): bool
    {
        return $this->operator !== '' && count($this->value) > 0;
    }

    public function apply(QueryBuilder $queryBuilder): void
    {
        //If no value is provided then we do not apply a filter
        if (!$this->isEnabled()) {
            return;
        }

        //Ensure we have an valid operator
        if(!in_array($this->operator, self::ALLOWED_OPERATOR_VALUES, true)) {
            throw new \RuntimeException('Invalid operator '. $this->operator . ' provided. Valid operators are '. implode(', ', self::ALLOWED_OPERATOR_VALUES));
        }

        if ($this->operator === 'ANY') {
            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, 'IN', $this->value);
        } elseif ($this->operator === 'NONE') {
            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, 'NOT IN', $this->value);
        } else {
            throw new \RuntimeException('Unknown operator '. $this->operator . ' provided. Valid operators are '. implode(', ', self::ALLOWED_OPERATOR_VALUES));
        }
    }
}
