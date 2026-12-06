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

namespace App\EntityListeners;

use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Exceptions\ActiveReservationsException;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Safety net: part lots and BOM entries must never be removed (or moved to another part or project) while they still
 * have reservations for planned builds, as that would silently break the "Total = Available + Reserved" invariant.
 * The normal paths already guard against this with friendly error messages (or validation); this only catches paths
 * we didn't anticipate, changes that are not validated (like reverting an element via the history), and reservations
 * that were made by another request after the element was loaded.
 */
#[AsEntityListener(event: Events::preRemove, method: 'preRemovePartLot', entity: PartLot::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdatePartLot', entity: PartLot::class)]
#[AsEntityListener(event: Events::preRemove, method: 'preRemoveBomEntry', entity: ProjectBOMEntry::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdateBomEntry', entity: ProjectBOMEntry::class)]
class ActiveReservationsGuardListener
{
    public function preRemovePartLot(PartLot $lot, PreRemoveEventArgs $args): void
    {
        if ($this->hasActiveReservations($lot, $args)) {
            throw new ActiveReservationsException('Cannot remove a part lot that still has active reservations for planned builds!');
        }
    }

    public function preUpdatePartLot(PartLot $lot, PreUpdateEventArgs $args): void
    {
        //The reserved stock must stay stock of the part its BOM entries use (see PartLot::validate())
        if ($args->hasChangedField('part') && $this->hasActiveReservations($lot, $args)) {
            throw new ActiveReservationsException('Cannot move a part lot that has active reservations for planned builds to another part!');
        }
    }

    public function preRemoveBomEntry(ProjectBOMEntry $entry, PreRemoveEventArgs $args): void
    {
        if ($this->hasActiveReservations($entry, $args)) {
            throw new ActiveReservationsException('Cannot remove a BOM entry that still has active reservations for planned builds!');
        }
    }

    public function preUpdateBomEntry(ProjectBOMEntry $entry, PreUpdateEventArgs $args): void
    {
        //The reservations must stay with the part and project they were made for (see ProjectBOMEntry::validate())
        if (($args->hasChangedField('part') || $args->hasChangedField('project')) && $this->hasActiveReservations($entry, $args)) {
            throw new ActiveReservationsException('Cannot change the part or project of a BOM entry that has active reservations for planned builds!');
        }
    }

    private function hasActiveReservations(PartLot|ProjectBOMEntry $element, PreRemoveEventArgs|PreUpdateEventArgs $args): bool
    {
        //The repository is retrieved from the event (and not injected), as injecting it would create a circular
        //dependency on the entity manager
        return $args->getObjectManager()->getRepository(PartLotReservation::class)->hasActiveReservations($element);
    }
}
