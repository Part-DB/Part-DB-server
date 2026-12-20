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


namespace App\Doctrine\Middleware;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Doctrine wraps middlewares in the order they are registered, so the first one applied ends up innermost
 * (closest to the raw connection) and therefore runs first. DAMA\DoctrineTestBundle registers its own
 * middleware with priority 100 and, being a static connection, opens a transaction immediately after
 * connecting. This middleware must run with a higher priority than that (i.e. be innermost) so the
 * "PRAGMA foreign_keys = ON" statement in SQLiteForeignKeysMiddlewareDriver is executed before DAMA's
 * transaction begins - SQLite silently ignores that pragma when set inside an already open transaction,
 * which would otherwise disable foreign key enforcement in the test suite.
 */
#[AsMiddleware(priority: 200)]
readonly class SQLiteForeignKeysMiddlewareWrapper implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new SQLiteForeignKeysMiddlewareDriver($driver);
    }
}
