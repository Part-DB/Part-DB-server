<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\EventSubscriber\UserSystem;

use App\Entity\UserSystem\User;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\UserSystem\CurrentUserProvider;
use App\Services\UserSystem\PermissionSchemaUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The purpose of this event subscriber is to check if the permission schema of the current user is up-to-date and upgrade it automatically if needed.
 */
readonly class UpgradePermissionsSchemaSubscriber implements EventSubscriberInterface
{
    public function __construct(private CurrentUserProvider $currentUserProvider, private PermissionSchemaUpdater $permissionSchemaUpdater, private EntityManagerInterface $entityManager, private EventCommentHelper $eventCommentHelper, private Security $security)
    {
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->currentUserProvider->getEffectiveUser();

        //Check if the user could be resolved, otherwise we can't upgrade the schema
        if (!$user instanceof User) {
            return;
        }

        if ($this->permissionSchemaUpdater->isSchemaUpdateNeededRecursively($user)) {
            //The message must not be used for the changes made by the user later in the same request
            $old_message = $this->eventCommentHelper->getMessage();
            $this->eventCommentHelper->setMessage('Automatic permission schema update');
            $this->permissionSchemaUpdater->userUpgradeSchemaRecursively($user);
            $this->entityManager->flush();
            $this->eventCommentHelper->setMessage($old_message);

            //API token requests must not start a session, and nobody would see the message there
            if ($this->security->getFirewallConfig($event->getRequest())?->isStateless() !== true) {
                /** @var Session $session */
                $session = $event->getRequest()->getSession();
                $session->getFlashBag()->add('notice', 'user.permissions_schema_updated');
            }
        }
    }

    public static function getSubscribedEvents(): array
    {
        //This must run after the firewall (priority 8), as the user is needed, but before API Platform applies the request
        //data to the entities (priority 2). Otherwise, the data would be saved without being validated.
        return [KernelEvents::REQUEST => ['onRequest', 7]];
    }
}
