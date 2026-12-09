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

/**
 * A filter, whose settings can be stored (e.g. as JSON in the database, like a custom view) and restored later.
 * See NormalizableFilterTrait for an implementation based on the SerializableConstraintInterface constraints of a filter.
 */
interface NormalizableFilterInterface extends FilterInterface
{
    /**
     * Returns the version of the normalized form of this filter, which is stored in toNormalized().
     * It is increased, when a constraint is renamed or its normalized form is changed.
     */
    public function getNormalizedVersion(): int;

    /**
     * Returns the enabled constraints of this filter in a form, which can be encoded as JSON and stored.
     * Only the settings the user chose are contained, so it does not depend on the filter form.
     * @return array{version: int, constraints: array<string, mixed>}
     */
    public function toNormalized(): array;

    /**
     * Applies the constraints of the given normalized filter (see toNormalized()) to this filter.
     * A constraint, which can not be restored (e.g. as the entity it refers to was deleted), is left unchanged, and its
     * name is returned, so that the caller can decide what to do with it.
     * @param  array<string, mixed>  $data
     * @return string[] The names of the constraints, which could not be restored
     * @throws \InvalidArgumentException If the data is no normalized filter of a supported version
     */
    public function fromNormalized(array $data): array;
}
