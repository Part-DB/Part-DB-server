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


namespace App\Services\UserSystem;

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Tells who the current user is, distinguishing between "who is logged in?" and "whose permissions and settings apply?".
 * It does not decide what the user is allowed to do, so the returned users can be disabled. Use the voters for that.
 * @see \App\Tests\Services\UserSystem\CurrentUserProviderTest
 */
final readonly class CurrentUserProvider
{
    public function __construct(private Security $security, private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Returns the logged-in user, or null if nobody is logged in.
     */
    public function getLoggedInUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    /**
     * Loads the logged-in user from the database again, so that unsaved changes of it are discarded. This has to be done
     * after clearing the entity manager, as the changed user would be used for permission checks and the session otherwise.
     */
    public function reloadLoggedInUser(): void
    {
        $id = $this->getLoggedInUser()?->getID();
        $user = $id === null ? null : $this->entityManager->find(User::class, $id);
        if ($user !== null) {
            $this->security->getToken()?->setUser($user);
        }
    }

    /**
     * Returns the user whose permissions and settings apply currently: The logged-in user, or the anonymous user if
     * nobody is logged in.
     * @return User|null Null, if the anonymous user does not exist in the database, or the logged-in user is not a Part-DB user
     */
    public function getEffectiveUser(): ?User
    {
        return $this->resolveFromToken($this->security->getToken());
    }

    /**
     * Same as getEffectiveUser(), but for the given token. Voters must use this (via VoterHelper), as the token they
     * have to decide on is not necessarily the one of the current user.
     * @return User|null Null, if the anonymous user does not exist in the database, or the user of the token is not a Part-DB user
     */
    public function resolveFromToken(?TokenInterface $token): ?User
    {
        $user = $token?->getUser();
        if ($user === null) {
            return $this->entityManager->getRepository(User::class)->getAnonymousUser();
        }

        //Never treat an unknown type of user as anonymous
        return $user instanceof User ? $user : null;
    }
}
