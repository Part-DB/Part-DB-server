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
use RuntimeException;

/**
 * Similar to NumberConstraint but for DateTime values
 */
class DateTimeConstraint extends AbstractConstraint implements SerializableConstraintInterface
{
    use NormalizationHelperTrait;

    protected const ALLOWED_OPERATOR_VALUES = ['=', '!=', '<', '>', '<=', '>=', 'BETWEEN'];

    public function __construct(
        string $property,
        ?string $identifier = null,
        /**
         * The value1 used for comparison (this is the main one used for all mono-value comparisons)
         */
        protected \DateTimeInterface|null $value1 = null,
        protected ?string $operator = null,
        /**
         * The second value used when operator is RANGE; this is the upper bound of the range
         */
        protected \DateTimeInterface|null $value2 = null,
        /**
         * True, if the values are dates without a time (e.g. edited with a DateType). They denote a calendar day
         * instead of a point in time, which matters when the constraint is stored and restored in another timezone.
         */
        protected bool $dateOnly = false,
        /**
         * True, if the property is a calendar day, which is stored as midnight UTC, no matter in which timezone it was
         * entered. The days of the values are compared with it then, instead of their midnight in the current timezone.
         */
        protected bool $storedAsUtcDate = false)
    {
        parent::__construct($property, $identifier);
    }

    public function getValue1(): ?\DateTimeInterface
    {
        return $this->value1;
    }

    public function setValue1(\DateTimeInterface|null $value1): void
    {
        $this->value1 = $value1;
    }

    public function getValue2(): ?\DateTimeInterface
    {
        return $this->value2;
    }

    public function setValue2(?\DateTimeInterface $value2): void
    {
        $this->value2 = $value2;
    }

    public function getOperator(): string|null
    {
        return $this->operator;
    }

    /**
     * @param  string  $operator
     */
    public function setOperator(?string $operator): void
    {
        $this->operator = $operator;
    }

    public function isEnabled(): bool
    {
        return $this->value1 !== null
            && ($this->operator !== null && $this->operator !== '');
    }

    public function isDateOnly(): bool
    {
        return $this->dateOnly;
    }

    /**
     * The date-times are normalized with their UTC offset, so that they denote the same point in time when they are
     * restored in another timezone (e.g. a stored filter opened by a user of another timezone). Dates without a time
     * are normalized without one, as they denote a calendar day in all timezones.
     */
    public function toNormalized(): array
    {
        $format = $this->dateOnly ? 'Y-m-d' : \DateTimeInterface::ATOM;

        return [
            'operator' => $this->operator,
            'value1' => $this->value1?->format($format),
            'value2' => $this->value2?->format($format),
        ];
    }

    /**
     * The date-times are restored in the current default timezone (which is the timezone of the current user), as the
     * forms show them in that timezone.
     */
    public function fromNormalized(array $data): void
    {
        $operator = self::readNormalizedOperator($data, self::ALLOWED_OPERATOR_VALUES);
        $value1 = $this->readNormalizedDateTime($data, 'value1');
        $value2 = $this->readNormalizedDateTime($data, 'value2');
        if ($operator === 'BETWEEN' && $value2 === null) {
            throw new \InvalidArgumentException('The operator BETWEEN needs two values!');
        }

        $this->operator = $operator;
        $this->value1 = $value1;
        $this->value2 = $value2;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function readNormalizedDateTime(array $data, string $key): ?\DateTime
    {
        $value = self::readNormalizedString($data, $key);
        if ($value === null) {
            return null;
        }

        $timezone = new \DateTimeZone(date_default_timezone_get());
        if ($this->dateOnly) {
            $dateTime = \DateTime::createFromFormat('!Y-m-d', $value, $timezone);
        } else {
            $dateTime = \DateTime::createFromFormat(\DateTimeInterface::ATOM, $value);
            $dateTime = $dateTime !== false ? $dateTime->setTimezone($timezone) : false;
        }

        //createFromFormat() accepts overflowing values (e.g. the 31st of February), which are reported as warnings
        $errors = \DateTime::getLastErrors();
        if ($dateTime === false || ($errors !== false && $errors['warning_count'] > 0)) {
            throw new \InvalidArgumentException(sprintf('"%s" is no valid date in the normalized constraint!', $value));
        }

        return $dateTime;
    }

    /**
     * Returns the point in time the property is compared with for the given value.
     */
    private function toComparedValue(\DateTimeInterface $value): \DateTimeInterface
    {
        return $this->storedAsUtcDate ? new \DateTimeImmutable($value->format('Y-m-d'), new \DateTimeZone('UTC')) : $value;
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

        if ($this->operator !== 'BETWEEN') {
            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier, $this->operator, $this->toComparedValue($this->value1));
        }  else {
            if ($this->value2 === null) {
                throw new RuntimeException("Cannot use operator BETWEEN without value2!");
            }

            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier . '1', '>=', $this->toComparedValue($this->value1));
            $this->addSimpleAndConstraint($queryBuilder, $this->property, $this->identifier . '2', '<=', $this->toComparedValue($this->value2));
        }
    }
}
