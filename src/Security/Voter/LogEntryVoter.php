<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Security\Voter;

use App\Services\UserSystem\VoterHelper;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJobPart;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\UserSystem\CustomView;
use App\Entity\UserSystem\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @phpstan-extends Voter<non-empty-string, AbstractLogEntry>
 */
final class LogEntryVoter extends Voter
{
    final public const ALLOWED_OPS = ['read', 'show_details', 'delete'];

    /**
     * Target classes, which have no show_history permission. Details of log entries for these behave like the read permission.
     */
    private const TARGETS_WITHOUT_HISTORY_PERMISSION = [
        BulkInfoProviderImportJob::class,
        BulkInfoProviderImportJobPart::class,
        CustomView::class,
    ];

    public function __construct(private readonly Security $security, private readonly VoterHelper $helper)
    {
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $this->helper->resolveUser($token);

        if (!$subject instanceof AbstractLogEntry) {
            throw new \InvalidArgumentException('The subject must be an instance of '.AbstractLogEntry::class);
        }

        if ('delete' === $attribute) {
            return $this->helper->isGranted($token, 'system', 'delete_logs', $vote);
        }

        if ('read' === $attribute) {
            //Allow read of the users own log entries
            if (
                $subject->getUser() === $user
                && $this->helper->isGranted($token, 'self', 'show_logs', $vote)
            ) {
                return true;
            }

            return $this->helper->isGranted($token, 'system', 'show_logs', $vote);
        }

        if ('show_details' === $attribute) {
            //To view details of a element related log entry, the user needs to be able to view the history of this entity type
            $targetClass = $subject->getTargetClass();

            //Users may always view details of log entries where they acted on themselves (e.g. login, logout),
            //if they are allowed to read their own log entries
            if (
                null !== $user
                && $targetClass !== null
                && is_a($targetClass, User::class, true)
                && $subject->getUser() === $user
                && $subject->getTargetID() === $user->getID()
                && $this->helper->isGranted($token, 'self', 'show_logs', $vote)
            ) {
                return true;
            }

            if (null !== $targetClass && !in_array($targetClass, self::TARGETS_WITHOUT_HISTORY_PERMISSION, true)) {
                return $this->security->isGranted('show_history', $targetClass);
            }

            //In other cases, this behaves like the read permission
            return $this->voteOnAttribute('read', $subject, $token);
        }

        return false;
    }

    protected function supports($attribute, $subject): bool
    {
        if ($subject instanceof AbstractLogEntry) {
            return in_array($attribute, static::ALLOWED_OPS, true);
        }

        return false;
    }

    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, static::ALLOWED_OPS, true);
    }

    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, AbstractLogEntry::class, true);
    }
}
