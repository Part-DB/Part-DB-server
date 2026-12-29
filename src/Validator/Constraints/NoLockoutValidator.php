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

namespace App\Validator\Constraints;

use Doctrine\ORM\EntityManagerInterface;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\CurrentUserProvider;
use App\Services\UserSystem\PermissionManager;
use Symfony\Component\Form\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

class NoLockoutValidator extends ConstraintValidator
{
    public function __construct(protected PermissionManager $resolver, protected CurrentUserProvider $currentUserProvider,
        private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Checks if the passed value is valid.
     *
     * @param mixed      $value      The value that should be validated
     * @param Constraint $constraint The constraint for the validation
     */
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NoLockout) {
            throw new UnexpectedTypeException($constraint, NoLockout::class);
        }

        $perm_holder = $value;

        //Prevent that a user revokes its own change_permission perm (prevent the user to lock out itself)
        if ($perm_holder instanceof User || $perm_holder instanceof Group) {
            $user = $this->currentUserProvider->getEffectiveUser();

            //Check if the change_permission permission has changed from allow to disallow. Users who never had it can not
            //lock out themselves
            if ($user instanceof User
                && $this->resolver->inherit($user, 'users', 'edit_permissions') !== true
                && $this->couldEditPermissionsBefore($user)) {
                $this->context->addViolation($constraint->message);
            }
        } else {
            throw new \LogicException('The NoLockout constraint can only be used on User or Group objects.');
        }
    }

    /**
     * Checks if the given user was allowed to edit permissions according to the data in the database, so without the
     * changes which are not saved yet.
     */
    private function couldEditPermissionsBefore(User $user): bool
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();

        $holder = $user;
        while ($holder !== null) {
            //The original data is only available for loaded entities
            $this->entityManager->initializeObject($holder);
            $original = $unitOfWork->getOriginalEntityData($holder);

            $value = $original['permissions.data']['users']['edit_permissions'] ?? null;
            if ($value !== null) {
                return $value;
            }

            $holder = $original[$holder instanceof User ? 'group' : 'parent'] ?? null;
        }

        return false;
    }
}
