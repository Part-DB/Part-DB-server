<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Services\LogSystem;

use App\Entity\Attachments\Attachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\LogTargetType;

/**
 * The state of a single undo or revert operation of the TimeTravel service, shared between all elements it affects.
 */
final class RevertContext
{
    /** @var \WeakMap<AbstractDBElement, true> The elements that were already reverted */
    private \WeakMap $reverted;

    /** @var array<string, AbstractDBElement> The elements that were undeleted, but are not in the database yet */
    private array $undeleted = [];

    /** @var AbstractDBElement[] The elements that were removed, because they did not exist yet */
    private array $removed = [];

    /** @var \WeakMap<AbstractDBElement, string[]> The collections that still have their current state, by their owner */
    private \WeakMap $keptCollections;

    private bool $incomplete = false;

    private bool $stockKept = false;

    /** @var \WeakMap<Attachment, array<string, string|null>> The fields describing the file, before the operation */
    private \WeakMap $originalFiles;

    /** @var \WeakMap<Attachment, true> The attachments that keep their current file */
    private \WeakMap $keptFiles;

    private bool $elementsSkipped = false;

    /**
     * @param  bool  $forSaving Whether the changes will be written to the database, and are not only displayed
     * @param  (\Closure(AbstractDBElement): bool)|null  $mayRevert Decides whether an associated element may be reverted
     */
    public function __construct(public readonly bool $forSaving, private readonly ?\Closure $mayRevert = null)
    {
        $this->reverted = new \WeakMap();
        $this->keptCollections = new \WeakMap();
        $this->originalFiles = new \WeakMap();
        $this->keptFiles = new \WeakMap();
    }

    public function mayRevert(AbstractDBElement $element): bool
    {
        return $this->mayRevert === null || ($this->mayRevert)($element);
    }

    /**
     * Marks the element as reverted.
     * @return bool False if the element was already reverted before
     */
    public function markReverted(AbstractDBElement $element): bool
    {
        if (isset($this->reverted[$element])) {
            return false;
        }
        $this->reverted[$element] = true;

        return true;
    }

    public function addUndeleted(AbstractDBElement $element): void
    {
        $this->undeleted[$this->key($element::class, $element->getID())] = $element;
    }

    /**
     * Returns the element with the given class and ID, if it was undeleted in this operation.
     * @param  class-string  $class
     */
    public function getUndeleted(string $class, int $id): ?AbstractDBElement
    {
        return $this->undeleted === [] ? null : ($this->undeleted[$this->key($class, $id)] ?? null);
    }

    /**
     * @return AbstractDBElement[]
     */
    public function getAllUndeleted(): array
    {
        return array_values($this->undeleted);
    }

    public function addRemoved(AbstractDBElement $element): void
    {
        $this->removed[] = $element;
    }

    /**
     * @return AbstractDBElement[]
     */
    public function getRemoved(): array
    {
        return $this->removed;
    }

    /**
     * Marks that the collection was not reverted for display, because it contains too many elements.
     */
    public function markCollectionKept(AbstractDBElement $element, string $collection_name): void
    {
        $this->keptCollections[$element] = [...($this->keptCollections[$element] ?? []), $collection_name];
    }

    /**
     * Whether the collection of the element is displayed in its current state.
     */
    public function isCollectionKept(AbstractDBElement $element, string $collection_name): bool
    {
        return in_array($collection_name, $this->keptCollections[$element] ?? [], true);
    }

    /**
     * Whether the stock of a part lot was not reverted, because it was moved from or to another lot since then.
     */
    public function isStockKept(): bool
    {
        return $this->stockKept;
    }

    /**
     * Returns the given data from the first call for the attachment, as it can be changed multiple times.
     *
     * @param  array<string, string|null>  $current
     * @return array<string, string|null>
     */
    public function rememberOriginalFile(Attachment $attachment, array $current): array
    {
        return $this->originalFiles[$attachment] ??= $current;
    }

    public function setFileKept(Attachment $attachment, bool $kept): void
    {
        if ($kept) {
            $this->keptFiles[$attachment] = true;
        } else {
            unset($this->keptFiles[$attachment]);
        }
    }

    /**
     * Whether an attachment keeps its current file, because the old one does not exist anymore.
     */
    public function areFilesKept(): bool
    {
        return count($this->keptFiles) > 0;
    }

    public function markStockKept(): void
    {
        $this->stockKept = true;
    }

    /**
     * Whether some elements could not be restored, because an element they need (e.g. the other part of a part
     * association) does not exist anymore.
     */
    public function areElementsSkipped(): bool
    {
        return $this->elementsSkipped;
    }

    public function markElementsSkipped(): void
    {
        $this->elementsSkipped = true;
    }

    /**
     * Whether some values could not be restored completely, because the log only contains a shortened version of them.
     */
    public function isIncomplete(): bool
    {
        return $this->incomplete;
    }

    public function markIncomplete(): void
    {
        $this->incomplete = true;
    }

    /**
     * @param  class-string  $class
     */
    private function key(string $class, ?int $id): string
    {
        try {
            //Associations and log entries can refer to the abstract base class of an element (e.g. Attachment)
            $type = LogTargetType::fromElementClass($class)->value;
        } catch (\InvalidArgumentException) {
            $type = $class;
        }

        return $type.':'.$id;
    }
}
