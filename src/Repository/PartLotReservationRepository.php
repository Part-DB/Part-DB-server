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

use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\ProjectBOMEntry;

/**
 * @extends DBElementRepository<PartLotReservation>
 */
class PartLotReservationRepository extends DBElementRepository
{
    /**
     * Checks whether the given part lot or BOM entry still has reservations that are not about to be removed (e.g.
     * together with their planned build). The database is checked too, as the reservations that were loaded with the
     * element can be outdated: a planned build could have reserved stock on it in another request in the meantime.
     */
    public function hasActiveReservations(PartLot|ProjectBOMEntry $element): bool
    {
        $reservations = $element->getReservations()->toArray();

        if (null !== $element->getID()) {
            $field = $element instanceof PartLot ? 'partLot' : 'bomEntry';
            array_push($reservations, ...$this->findBy([$field => $element]));
        }

        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        foreach ($reservations as $reservation) {
            if (!$unitOfWork->isScheduledForDelete($reservation)) {
                return true;
            }
        }

        return false;
    }
}
