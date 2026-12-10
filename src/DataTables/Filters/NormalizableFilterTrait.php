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

namespace App\DataTables\Filters;

use App\DataTables\Filters\Constraints\AbstractConstraint;
use App\DataTables\Filters\Constraints\SerializableConstraintInterface;

/**
 * Implements NormalizableFilterInterface for a filter, whose constraints are properties implementing
 * SerializableConstraintInterface. Each enabled constraint is stored under its property name.
 * Constraints, which can not be found this way (e.g. a collection of constraints), can be handled by overriding
 * normalizeCustomConstraints() and restoreCustomConstraint().
 */
trait NormalizableFilterTrait
{
    /**
     * See NormalizableFilterInterface::getNormalizedVersion(). Increase it, when a constraint is renamed or its
     * normalized form is changed, and convert the data of the older versions in migrateNormalizedConstraints().
     */
    abstract public function getNormalizedVersion(): int;

    public function toNormalized(): array
    {
        $constraints = [];
        foreach ($this->getSerializableConstraints() as $name => $constraint) {
            if ($constraint->isEnabled()) {
                $constraints[$name] = $constraint->toNormalized();
            }
        }

        return [
            'version' => $this->getNormalizedVersion(),
            'constraints' => array_merge($constraints, $this->normalizeCustomConstraints()),
        ];
    }

    public function fromNormalized(array $data): array
    {
        $version = $data['version'] ?? null;
        if (!is_int($version) || $version < 1 || $version > $this->getNormalizedVersion()) {
            throw new \InvalidArgumentException('The normalized filter has an unsupported version!');
        }

        $constraints = $data['constraints'] ?? null;
        if (!is_array($constraints)) {
            throw new \InvalidArgumentException('The normalized filter has no constraints!');
        }
        $constraints = $this->migrateNormalizedConstraints($constraints, $version);

        $serializable = $this->getSerializableConstraints();
        $failed = [];
        foreach ($constraints as $name => $constraintData) {
            $name = (string) $name;
            try {
                if (!is_array($constraintData)) {
                    throw new \InvalidArgumentException('The normalized constraint must be an array!');
                }

                if (isset($serializable[$name])) {
                    $serializable[$name]->fromNormalized($constraintData);
                } elseif (!$this->restoreCustomConstraint($name, $constraintData)) {
                    throw new \InvalidArgumentException('Unknown constraint!');
                }
            } catch (\InvalidArgumentException) {
                $failed[] = $name;
            }
        }

        return $failed;
    }

    /**
     * Returns the normalized form of the constraints of this filter, which are not found by
     * getSerializableConstraints(), by their name. Only enabled constraints should be returned.
     * @return array<string, mixed>
     */
    protected function normalizeCustomConstraints(): array
    {
        return [];
    }

    /**
     * Restores a constraint, which was returned by normalizeCustomConstraints().
     * @param  array<mixed>  $data
     * @return bool True if the constraint was restored, false if the name is unknown
     * @throws \InvalidArgumentException If the data is invalid
     */
    protected function restoreCustomConstraint(string $name, array $data): bool
    {
        return false;
    }

    /**
     * Converts the normalized constraints of an older version (see getNormalizedVersion()) to the current version.
     * @param  array<mixed>  $constraints
     * @return array<mixed>
     */
    protected function migrateNormalizedConstraints(array $constraints, int $version): array
    {
        return $constraints;
    }

    /**
     * Returns the constraints of this filter, which are stored in its normalized form, by their property name.
     * @return array<string, AbstractConstraint&SerializableConstraintInterface>
     */
    private function getSerializableConstraints(): array
    {
        $constraints = [];
        foreach ((new \ReflectionClass($this))->getProperties() as $property) {
            $value = $property->getValue($this);
            if ($value instanceof AbstractConstraint && $value instanceof SerializableConstraintInterface) {
                $constraints[$property->getName()] = $value;
            }
        }

        return $constraints;
    }
}
