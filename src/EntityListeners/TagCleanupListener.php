<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\EntityListeners;

use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Repository\Parts\TagRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Deletes the tags which are marked to be deleted automatically (see Tag::isAutoDelete()), when the last part using
 * them does not use them anymore, because the tag was removed from the part or the part was deleted.
 *
 * The tags to check are collected while the changes are computed, and deleted after they were written, so the
 * database tells if a part still uses the tag (e.g. a part which was not loaded).
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class TagCleanupListener
{
    /** @var array<int, int> The IDs of the tags to check after the flush */
    private array $candidates = [];

    private bool $cleaning = false;

    public function onFlush(OnFlushEventArgs $event): void
    {
        $uow = $event->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledCollectionUpdates() as $collection) {
            if ($collection->getOwner() instanceof Part && $collection->getMapping()->fieldName === 'tagEntities') {
                foreach ($collection->getDeleteDiff() as $tag) {
                    $this->addCandidate($tag);
                }
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Part) {
                foreach ($entity->getTagEntities() as $tag) {
                    $this->addCandidate($tag);
                }
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($this->cleaning || $this->candidates === []) {
            return;
        }

        $ids = $this->candidates;
        $this->candidates = [];

        $em = $event->getObjectManager();
        /** @var TagRepository $repo */
        $repo = $em->getRepository(Tag::class);
        $ids = array_values($ids);

        $this->cleaning = true;
        try {
            //Another request can assign a candidate tag to a part concurrently, and deleting the tag would then remove
            //that assignment through the cascade. So the tags are locked first, which waits for pending assignments,
            //and the usage is checked afterwards in a separate statement, which sees the committed assignments.
            $em->wrapInTransaction(static function () use ($em, $repo, $ids): void {
                $repo->lockAutoDeleteTags($ids);

                $unused = $repo->findUnusedAutoDeleteTags($ids);
                if ($unused === []) {
                    return;
                }

                foreach ($unused as $tag) {
                    $em->remove($tag);
                }
                $em->flush();
            });
        } finally {
            $this->cleaning = false;
        }
    }

    private function addCandidate(mixed $tag): void
    {
        if ($tag instanceof Tag && $tag->isAutoDelete() && $tag->getID() !== null) {
            $this->candidates[$tag->getID()] = $tag->getID();
        }
    }
}
