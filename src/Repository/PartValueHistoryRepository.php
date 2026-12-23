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

namespace App\Repository;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartValueHistoryEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PartValueHistoryEntry>
 * @see \App\Tests\Services\ValueHistory\ValueHistoryRecorderTest
 */
class PartValueHistoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PartValueHistoryEntry::class);
    }

    /**
     * Returns whether a value history was recorded for the given part.
     */
    public function hasHistory(Part $part): bool
    {
        if ($part->getID() === null) {
            return false;
        }

        return $this->createQueryBuilder('entry')
            ->select('1')
            ->where('entry.part = :part')
            ->setParameter('part', $part)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    /**
     * Returns the value history of the given part in the given time range, ordered by metric, series and day.
     * As a value can be valid until the next entry, the last entry of each series before the start of the range is
     * included too (if there is one), so that the value at the start of the range is known.
     * @param  \DateTimeImmutable|null  $from  The first day, or null for the whole history
     * @param  \DateTimeImmutable|null  $to  The last day, or null for today
     * @return PartValueHistoryEntry[]
     */
    public function findForPart(Part $part, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        $qb = $this->createQueryBuilder('entry')
            ->where('entry.part = :part')
            ->setParameter('part', $part)
            ->orderBy('entry.metric', 'ASC')
            ->addOrderBy('entry.series', 'ASC')
            ->addOrderBy('entry.day', 'ASC');

        if ($to !== null) {
            $qb->andWhere('entry.day <= :to')->setParameter('to', PartValueHistoryEntry::dayOf($to), Types::DATETIME_IMMUTABLE);
        }

        if ($from !== null) {
            $from = PartValueHistoryEntry::dayOf($from);
            $qb->andWhere($qb->expr()->orX(
                'entry.day >= :from',
                //The last entry before the range
                'entry.day = (SELECT MAX(previous.day) FROM '.PartValueHistoryEntry::class.' previous WHERE previous.part = entry.part'
                .' AND previous.metric = entry.metric AND previous.series = entry.series AND previous.day < :from)'
            ))->setParameter('from', $from, Types::DATETIME_IMMUTABLE);
        }

        //The entries are written directly into the database, so the ones already loaded may be outdated
        return $qb->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }
}
