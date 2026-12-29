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

namespace App\Services\System;

use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Path;

/**
 * The SQLite database can be located in the attachment folders (this is the default of the docker images). This class
 * recognizes its files, so that they are not treated like attachments.
 */
final class SQLiteDatabaseFile
{
    /** @var string[] The files SQLite creates beside the database */
    private const SUFFIXES = ['', '-journal', '-wal', '-shm'];

    /**
     * Checks if the given path belongs to the database of the given connection. The file does not have to exist.
     */
    public static function matches(Connection $connection, string $path): bool
    {
        $database = $connection->getParams()['path'] ?? null;
        if (!is_string($database) || $database === '') { //No SQLite database
            return false;
        }

        $databases = array_unique([self::normalize($database), realpath($database) ?: $database]);
        $path = self::normalize($path);

        return array_any($databases, static fn (string $database): bool =>
            array_any(self::SUFFIXES, static fn (string $suffix): bool => $database.$suffix === $path));
    }

    private static function normalize(string $path): string
    {
        return Path::join(realpath(dirname($path)) ?: Path::canonicalize(dirname($path)), basename($path));
    }
}
