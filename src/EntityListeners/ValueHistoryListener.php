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

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\ValueHistory\ValueHistoryCollector;
use App\Services\ValueHistory\ValueHistoryRecorder;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Records the values of the parts which were changed (the part itself, its lots, orderdetails, prices or parameters)
 * in their value history. This happens wherever a part is changed (in the UI, via the API, by an info provider or in
 * a bulk import), so it is done when the changes are written.
 * @see \App\Tests\EntityListeners\ValueHistoryListenerTest
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ValueHistoryListener
{
    /** @var array<int, Part> The parts changed in the current flush, by object ID */
    private array $changed = [];
    /** @var array<int, true> The parts deleted in the current flush, by object ID */
    private array $deleted = [];

    public function __construct(
        private readonly ValueHistoryCollector $collector,
        private readonly ValueHistoryRecorder $recorder,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->collector->getRecordedMetrics() === []) {
            return;
        }

        $uow = $event->getObjectManager()->getUnitOfWork();
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates()] as $entities) {
            foreach ($entities as $entity) {
                $this->markChanged($this->partOf($entity));
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            //If e.g. a lot was moved to another part, the values of the part it belonged to changed too
            $changes = $uow->getEntityChangeSet($entity);
            foreach (['part', 'element', 'orderdetail'] as $field) {
                $this->markChanged($this->partOf($changes[$field][0] ?? null));
            }
        }
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            //Removed lots, orderdetails or parameters are usually not linked to their part anymore
            $original = $uow->getOriginalEntityData($entity);
            $this->markChanged($this->partOf($entity) ?? $this->partOf($original['part'] ?? $original['element'] ?? $original['orderdetail'] ?? null));
        }
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Part) {
                $this->deleted[spl_object_id($entity)] = true;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        $changed = array_diff_key($this->changed, $this->deleted);
        $this->changed = [];
        $this->deleted = [];

        foreach ($changed as $part) {
            try {
                $this->recorder->record($part);
            } catch (\Throwable $exception) {
                //The changes were saved already, the history must not make it look like they failed
                $this->logger->error('Could not record the value history of part '.$part->getID().': '.$exception->getMessage(),
                    ['exception' => $exception]);
            }
        }
    }

    private function markChanged(?Part $part): void
    {
        if ($part instanceof Part) {
            $this->changed[spl_object_id($part)] = $part;
        }
    }

    private function partOf(mixed $entity): ?Part
    {
        return match (true) {
            $entity instanceof Part => $entity,
            $entity instanceof PartLot, $entity instanceof Orderdetail => $entity->getPart(),
            $entity instanceof Pricedetail => $entity->getOrderdetail()?->getPart(),
            $entity instanceof PartParameter => $entity->getElement() instanceof Part ? $entity->getElement() : null,
            default => null,
        };
    }
}
