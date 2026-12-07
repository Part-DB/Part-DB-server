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

namespace App\DataTables\Filters\Constraints;

use Doctrine\ORM\EntityManagerInterface;

/**
 * A constraint, whose settings can be stored (e.g. as JSON in the database) and restored later.
 * The normalized form only describes what the user chose (operator and values), not how the constraint is applied
 * or edited, so it stays valid when the forms or the queries of the filters change.
 */
interface SerializableConstraintInterface
{
    /**
     * Returns the settings of this constraint as an array, which only consists of scalar values and arrays, so that it
     * can be encoded as JSON. Entities are represented by their ID.
     * @return array<string, mixed>
     */
    public function toNormalized(): array;

    /**
     * Restores the settings of this constraint from the result of toNormalized().
     * The data is validated completely before anything is changed, so the constraint is left unchanged if the data
     * is invalid.
     * @param  array<string, mixed>  $data
     * @param  EntityManagerInterface  $entityManager Used to load the entities, which the data refers to by their ID
     * @throws \InvalidArgumentException If the data is invalid, or an entity it refers to does not exist (anymore)
     */
    public function fromNormalized(array $data, EntityManagerInterface $entityManager): void;
}
