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
     * Whether the log entry can be undone (or reverted) on its own.
     */
    public function canUndo(AbstractLogEntry $log, EventUndoMode $mode): bool
    {
        //The removal of a BOM entry is also logged for the part, but restoring it changes the project
        if ($mode === EventUndoMode::UNDO && $log instanceof CollectionElementDeleted
            && $log->getDeletedElementType() === LogTargetType::PROJECT_BOM_ENTRY && !$this->isGranted(Project::class)) {
            return false;
        }

        $class = $log->getTargetClass();
        //A deleted attachment can only be restored with the entry of the element it was removed from, as its type is unknown
        $subject = $this->getSubject($log) ?? (is_a($class, Attachment::class, true) ? null : $class);

        return $subject !== null && $this->isGranted($subject);
    }

    /**
     * Whether the log entry can be undone together with all other changes of its request.
     *
     * @param  class-string<AbstractDBElement>|null  $owner_class The class of the element, the target was removed from
     */
    public function canUndoWithRequest(AbstractLogEntry $log, ?string $owner_class): bool
    {
        $subject = $this->getSubject($log) ?? $owner_class;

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
     * Returns the element or class whose permissions apply to the target of the log entry. This is null for attachments
     * and parameters that do not exist anymore: the log only contains their base class, but not the type of their owner.
     */
    private function getSubject(AbstractLogEntry $log): AbstractDBElement|string|null
    {
        $class = $log->getTargetClass();
        if (is_a($class, Attachment::class, true)) {
            return $this->em->find(Attachment::class, $log->getTargetID())?->getElement();
        }
        if (is_a($class, AbstractParameter::class, true)) {
            return $this->em->find(AbstractParameter::class, $log->getTargetID());
        }

        //The voter of BOM entries does not know the revert operation
        return is_a($class, ProjectBOMEntry::class, true) ? Project::class : $class;
    }

    private function isGranted(AbstractDBElement|string $subject): bool
    {
        return $this->security->isGranted('revert_element', $subject);
    }
}
