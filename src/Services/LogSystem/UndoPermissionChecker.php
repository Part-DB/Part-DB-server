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
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Decides which changes the current user is allowed to undo or revert.
 * @see \App\Tests\Services\LogSystem\UndoPermissionCheckerTest
 */
final readonly class UndoPermissionChecker
{
    public function __construct(private Security $security, private EntityManagerInterface $em)
    {
    }

    /**
     * Whether the log entry can be undone (or reverted) on its own. This is never allowed for the entries of attachments
     * and BOM entries, as their voters do not know the revert operation. They can only be undone with their whole request.
     */
    public function canUndo(AbstractLogEntry $log, EventUndoMode $mode): bool
    {
        //The removal of a BOM entry is also logged for the part, but restoring it changes the project
        if ($mode === EventUndoMode::UNDO && $log instanceof CollectionElementDeleted
            && $log->getDeletedElementType() === LogTargetType::BOM_ENTRY && !$this->isGranted(Project::class)) {
            return false;
        }

        $class = $log->getTargetClass();
        if ($class === null) {
            return false;
        }

        return $this->isGranted(is_a($class, AbstractParameter::class, true) ? $this->findParameter($log) ?? $class : $class);
    }

    /**
     * Whether the log entry can be undone together with all other changes of its request.
     *
     * @param  class-string<AbstractDBElement>|null  $owner_class The class of the element, the target was removed from
     */
    public function canUndoWithRequest(AbstractLogEntry $log, ?string $owner_class): bool
    {
        $class = $log->getTargetClass();
        if (is_a($class, Attachment::class, true)) {
            $attachment = $this->em->find($class, $log->getTargetID());
            $subject = $attachment instanceof Attachment ? $attachment->getElement() : $owner_class;
        } elseif (is_a($class, AbstractParameter::class, true)) {
            $subject = $this->findParameter($log) ?? $owner_class;
        } else {
            $subject = is_a($class, ProjectBOMEntry::class, true) ? Project::class : $class;
        }

        //Nothing is changed, if the attachment or parameter does not exist anymore and was not deleted by the request
        return $subject === null ? !$log instanceof ElementDeletedLogEntry : $this->isGranted($subject);
    }

    /**
     * Whether the element can be reverted together with the element it belongs to.
     */
    public function canRevertAssociated(AbstractDBElement $element): bool
    {
        //The voters of attachments and BOM entries do not know the revert operation, so their owner is decisive
        $subject = match (true) {
            $element instanceof Attachment => $element->getElement(),
            $element instanceof ProjectBOMEntry => $element->getProject() ?? Project::class,
            default => $element,
        };

        return $subject !== null && $this->isGranted($subject);
    }

    /**
     * The log only contains the base class of parameters, but the permissions depend on the element they belong to.
     */
    private function findParameter(AbstractLogEntry $log): ?AbstractParameter
    {
        return $this->em->find(AbstractParameter::class, $log->getTargetID());
    }

    private function isGranted(AbstractDBElement|string $subject): bool
    {
        return $this->security->isGranted('revert_element', $subject);
    }
}
