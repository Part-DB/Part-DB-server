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


namespace App\EventListener;

use App\Services\Doctrine\DatabaseVersionChecker;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Events;
use Doctrine\Migrations\Version\Direction;

/**
 * Aborts database migrations before anything is changed, if the version of the database server is not supported.
 */
#[AsDoctrineListener(event: Events::onMigrationsMigrating)]
final readonly class CheckDatabaseVersionBeforeMigrationListener
{
    public function __construct(private DatabaseVersionChecker $versionChecker)
    {
    }

    public function onMigrationsMigrating(MigrationsEventArgs $args): void
    {
        //Always allow to go back to an older version of Part-DB
        if ($args->getPlan()->getDirection() === Direction::DOWN) {
            return;
        }

        $problem = $this->versionChecker->getProblem();
        if ($problem !== null) {
            throw new \RuntimeException($problem.' The database was not changed. Update your database server (or go back to your previous version of Part-DB) and try again.');
        }
    }
}
