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

namespace App\Security\Voter;

use App\Entity\UserSystem\CustomView;
use App\Services\UserSystem\VoterHelper;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides on the custom views of the parts:
 * Everybody, who can see parts, can open the shared views. The own views can be created, changed and deleted with
 * the "create" operation of the "custom_views" permission. Shared views can only be created, changed and deleted
 * with the "share" operation, regardless of who created them.
 * @phpstan-extends Voter<string, CustomView|class-string<CustomView>>
 */
final class CustomViewVoter extends Voter
{
    private const ATTRIBUTES = ['read', 'create', 'edit', 'delete', 'share'];

    public function __construct(private readonly VoterHelper $helper)
    {
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $this->helper->resolveUser($token);

        if ($attribute === 'share') {
            return !$user->isAnonymousUser() && $this->helper->isGranted($token, 'custom_views', 'share', $vote);
        }

        if (!$this->helper->isGranted($token, 'parts', 'read', $vote)) {
            return false;
        }

        //Creating a view needs an owner, so the anonymous user can not save views
        if (!$subject instanceof CustomView) {
            return $attribute === 'create' && !$user->isAnonymousUser()
                && $this->helper->isGranted($token, 'custom_views', 'create', $vote);
        }

        $isOwner = $subject->getOwner() !== null && $subject->getOwner()->getID() === $user->getID();

        if ($attribute === 'read') {
            return $subject->isShared() || $isOwner;
        }

        //Changing or deleting a view
        if ($subject->isShared()) {
            return !$user->isAnonymousUser() && $this->helper->isGranted($token, 'custom_views', 'share', $vote);
        }

        return $isOwner && $this->helper->isGranted($token, 'custom_views', 'create', $vote);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, self::ATTRIBUTES, true)
            && ($subject instanceof CustomView || $subject === CustomView::class);
    }

    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, self::ATTRIBUTES, true);
    }

    public function supportsType(string $subjectType): bool
    {
        return $subjectType === 'string' || is_a($subjectType, CustomView::class, true);
    }
}
