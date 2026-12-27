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

namespace App\Services\LogSystem;

use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\LogLevel;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\UserSystem\User;
use App\Services\Misc\ConsoleInfoHelper;
use App\Services\UserSystem\CurrentUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @see \App\Tests\Services\LogSystem\EventLoggerTest
 */
class EventLogger
{
    protected LogLevel $minimum_log_level;

    public function __construct(
        protected EntityManagerInterface $em,
        protected Security $security,
        protected ConsoleInfoHelper $console_info_helper,
        protected RequestContextHelper $request_context_helper,
        protected CurrentUserProvider $currentUserProvider,
        // By default only log events which has minimum info level (debug levels are not logged)
        // 7 is lowest level (debug), 0 highest (emergency)
        int $minimum_log_level = 6,
        // Event classes specified here are not saved to DB
        protected array $blacklist = [],
        // Only the event classes specified here are saved to DB (set to []) to log all events
        protected array $whitelist = [],
    )
    {
        $this->minimum_log_level = LogLevel::tryFrom($minimum_log_level);
    }

    /**
     * Adds the given log entry to the Log, if the entry fullfills the global configured criterias.
     * The change will not be flushed yet.
     *
     * @return bool returns true, if the event was added to log
     */
    public function log(AbstractLogEntry $logEntry): bool
    {
        //If the user is not specified explicitly, set it to the current user
        if (!$logEntry->getUser() instanceof User) {
            $user = $this->currentUserProvider->getEffectiveUser();

            if ($user instanceof User) {
                //The entity manager could have been cleared since the user was loaded (e.g. by the preview of an undo).
                //An entry that references a detached user can not be saved.
                if ($user->getID() !== null && !$this->em->contains($user)) {
                    $user = $this->em->find(User::class, $user->getID()) ?? $user;
                }
                $logEntry->setUser($user);
            } elseif ($this->security->getUser() === null && !$logEntry instanceof LoginFailedLogEntry) {
                //If no anonymous user is available skip the log (needed for data fixtures). Failed logins must always be
                //logged, even if the anonymous user was deleted
                return false;
            }
            //Otherwise the logged-in user is not a Part-DB user, then log the event without a user
        }

        //Set the access method and request ID, if not already set explicitly on the log entry
        if (!$logEntry->getAccessMethod() instanceof AccessMethod) {
            $logEntry->setAccessMethod($this->request_context_helper->getAccessMethod());
        }
        if (!$logEntry->getRequestId() instanceof Uuid) {
            $logEntry->setRequestId($this->request_context_helper->getRequestId());
        }

        //Set the console user info, if the log entry was created in a console command
        if ($this->console_info_helper->isCLI()) {
            $logEntry->setCLIUsername($this->console_info_helper->getCLIUser() ?? 'Unknown');
        }

        if ($this->shouldBeAdded($logEntry)) {
            $this->em->persist($logEntry);

            return true;
        }

        return false;
    }

    /**
     * Same as log(), but this function can be safely called from within the onFlush() doctrine event, as it
     * updated the changesets of the unit of work.
     */
    public function logFromOnFlush(AbstractLogEntry $logEntry): bool
    {
        if ($this->log($logEntry)) {
            $uow = $this->em->getUnitOfWork();
            //As we call it from onFlush, we have to recompute the changeset here, according to https://www.doctrine-project.org/projects/doctrine-orm/en/2.14/reference/events.html#reference-events-on-flush
            $uow->computeChangeSet($this->em->getClassMetadata($logEntry::class), $logEntry);

            return true;
        }

        //If the normal log function does not get added to the log entry, we just do nothing
        return false;
    }

    /**
     * Adds the given log entry to the Log, if the entry fulfills the global configured criteria and flush afterward.
     *
     * @return bool returns true, if the event was added to log
     */
    public function logAndFlush(AbstractLogEntry $logEntry): bool
    {
        $tmp = $this->log($logEntry);
        $this->em->flush();

        return $tmp;
    }

    public function shouldBeAdded(
        AbstractLogEntry $logEntry,
        ?LogLevel $minimum_log_level = null,
        ?array $blacklist = null,
        ?array $whitelist = null
    ): bool {
        //Apply the global settings, if nothing was specified
        $minimum_log_level ??= $this->minimum_log_level;
        $blacklist ??= $this->blacklist;
        $whitelist ??= $this->whitelist;

        //Don't add the entry if it does not reach the minimum level
        if ($logEntry->getLevel()->lessImportThan($minimum_log_level)) {
            return false;
        }

        //Check if the event type is blacklisted
        if ($blacklist !== [] && $this->isObjectClassInArray($logEntry, $blacklist)) {
            return false;
        }
        //Check for whitelisting
        // By default, all things should be added
        return !($whitelist !== [] && !$this->isObjectClassInArray($logEntry, $whitelist));
    }

    /**
     * Check if the object type is given in the classes array. This also works for inherited types.
     *
     * @param object   $object  The object which should be checked
     * @param string[] $classes the list of class names that should be used for checking
     */
    protected function isObjectClassInArray(object $object, array $classes): bool
    {
        //Check if the class is directly in the classes array
        if (in_array($object::class, $classes, true)) {
            return true;
        }

        //Iterate over all classes and check for inheritance
        foreach ($classes as $class) {
            if ($object instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
