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

namespace App\Services\Parts;

use App\DataTables\Filters\PartFilter;
use App\Form\Filters\PartFilterType;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Restores a normalized part filter (e.g. the filter of a custom view) for the current user.
 * Only the constraints, which the filter form offers to the current user, are restored. Some constraints are only
 * offered with a certain permission (e.g. the project constraints need the permission to read projects), so a user
 * must not be able to use them by saving or opening a view.
 */
final readonly class PartFilterRestorer
{
    /**
     * @param  \Closure(): PartFilter  $partFilterFactory Creates a new PartFilter
     */
    public function __construct(
        private FormFactoryInterface $formFactory,
        #[AutowireServiceClosure(PartFilter::class)]
        private \Closure $partFilterFactory,
    ) {
    }

    /**
     * Applies the constraints of the given normalized filter (see PartFilter::toNormalized()) to the given filter, which
     * the current user can set in the filter form.
     * @param  array<string, mixed>  $normalized
     * @return string[] The names of the constraints, which could not be restored or which the user can not use
     * @throws \InvalidArgumentException If the data is no normalized filter of a supported version
     */
    public function restore(PartFilter $filter, array $normalized): array
    {
        //Restore the filter first, so that the constraints are checked under their current names (after a migration
        //of an older version of the normalized form)
        $restored = ($this->partFilterFactory)();
        $failed = $restored->fromNormalized($normalized);

        $current = $restored->toNormalized();
        $form = $this->formFactory->create(PartFilterType::class);
        foreach (array_keys($current['constraints']) as $name) {
            if (!$form->has((string) $name)) {
                unset($current['constraints'][$name]);
                $failed[] = (string) $name;
            }
        }

        return array_values(array_unique(array_merge($failed, $filter->fromNormalized($current))));
    }
}
