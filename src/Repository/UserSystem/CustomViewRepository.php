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

namespace App\Repository\UserSystem;

use App\Entity\UserSystem\CustomView;
use App\Entity\UserSystem\User;
use App\Repository\NamedDBElementRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends NamedDBElementRepository<CustomView>
 */
class CustomViewRepository extends NamedDBElementRepository
{
    /**
     * Returns the views, which the given user can see: their own views and the shared views of all users.
     * Without a user (e.g. for the anonymous user) only the shared views are returned.
     * @return CustomView[]
     */
    public function findVisibleFor(?User $user): array
    {
        return $this->createVisibleQueryBuilder($user)
            ->leftJoin('view.owner', 'owner')
            ->addSelect('owner')
            ->orderBy('view.name', \SortDirection::Ascending)
            ->addOrderBy('view.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Returns true, if the given user can see any view (see findVisibleFor()).
     */
    public function hasVisibleFor(?User $user): bool
    {
        return $this->createVisibleQueryBuilder($user)
            ->select('view.id')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    private function createVisibleQueryBuilder(?User $user): QueryBuilder
    {
        $qb = $this->createQueryBuilder('view');

        if ($user instanceof User && $user->getID() !== null) {
            $qb->where('view.shared = true OR view.owner = :user')
                ->setParameter('user', $user);
        } else {
            $qb->where('view.shared = true');
        }

        return $qb;
    }
}
