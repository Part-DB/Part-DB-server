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

use App\Entity\UserSystem\RemoteClient;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityRepository;
use RemoteMessenger\Client\RemoteClientRepositoryInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends EntityRepository<RemoteClient>
 */
class RemoteClientRepository extends EntityRepository implements RemoteClientRepositoryInterface
{
    /**
     * @return list<RemoteClient>
     */
    public function findByOwner(UserInterface $owner): array
    {
        return $this->findBy(['owner' => $owner], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Returns the clients which other users share.
     * @return list<RemoteClient>
     */
    public function findSharedByOthers(User $user): array
    {
        return $this->createQueryBuilder('client')
            ->addSelect('owner')
            ->join('client.owner', 'owner')
            ->where('client.shared = true')
            ->andWhere('client.owner != :user')
            ->setParameter('user', $user)
            ->orderBy('client.name', 'ASC')
            ->addOrderBy('client.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
