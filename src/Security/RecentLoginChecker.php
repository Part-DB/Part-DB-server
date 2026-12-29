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


namespace App\Security;

use App\Security\Voter\BrowserLoginVoter;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Ensures that the user has proven their identity recently, for code outside of controllers.
 * In controllers, use denyAccessUnlessGranted() with the IS_AUTHENTICATED_(VERY_)RECENTLY_IN_BROWSER attributes instead.
 */
final readonly class RecentLoginChecker
{
    public function __construct(private AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * @param bool $veryRecent If true, the shorter period for actions with a high impact is used
     * @throws AccessDeniedException if the login is too old. The user is asked to confirm their identity then.
     */
    public function denyUnlessRecentLogin(bool $veryRecent = false): void
    {
        $attribute = $veryRecent ? BrowserLoginVoter::ATTRIBUTE_VERY_RECENTLY : BrowserLoginVoter::ATTRIBUTE_RECENTLY;
        $decision = new AccessDecision();
        $decision->isGranted = $this->authorizationChecker->isGranted($attribute, null, $decision);

        if (!$decision->isGranted) {
            //The firewall needs the attribute and the decision to know, that confirming the identity is enough
            $exception = new AccessDeniedException($decision->getMessage());
            $exception->setAttributes($attribute);
            $exception->setAccessDecision($decision);

            throw $exception;
        }
    }
}
