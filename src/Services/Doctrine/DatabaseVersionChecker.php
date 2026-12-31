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


namespace App\Services\Doctrine;

use Doctrine\DBAL\Exception;

/**
 * Checks if the version of the connected database server is supported by Part-DB.
 * @see \App\Tests\Services\Doctrine\DatabaseVersionCheckerTest
 */
final readonly class DatabaseVersionChecker
{
    /** The officially required versions of the database servers. Keep this in sync with the README and the documentation */
    public const MINIMUM_VERSIONS = [
        'MySQL' => '8.0',
        'MariaDB' => '10.11',
        'PostgreSQL' => '12',
    ];

    /**
     * Older versions, which are not officially supported (and therefore not documented), but are not rejected, as they
     * have all features Part-DB needs. MariaDB supports natural sorting since 10.7.
     */
    private const TOLERATED_VERSIONS = [
        'MariaDB' => '10.7',
    ];

    public function __construct(private DBInfoHelper $dbInfoHelper)
    {
    }

    /**
     * Returns a message describing the problem, if the version of the connected database server is not supported.
     * The version reported by the server is used, as the configured serverVersion can be wrong or outdated.
     * @return string|null Null if the version is supported (or at least tolerated), or if it can not be determined
     * @throws Exception If the database is not reachable
     */
    public function getProblem(): ?string
    {
        return self::checkVersion($this->dbInfoHelper->getDatabaseType() ?? '', $this->dbInfoHelper->getDatabaseVersion() ?? '');
    }

    /**
     * Returns a message, if the version of the connected database server still works, but is not officially supported.
     * @return string|null Null if the version is officially supported, not supported at all, or can not be determined
     * @throws Exception If the database is not reachable
     */
    public function getWarning(): ?string
    {
        return self::checkToleratedVersion($this->dbInfoHelper->getDatabaseType() ?? '', $this->dbInfoHelper->getDatabaseVersion() ?? '');
    }

    /**
     * Checks the given version string, like it is returned by the VERSION() function of the database server.
     * @param  string  $type The database type, as returned by DBInfoHelper::getDatabaseType()
     * @return string|null The message describing the problem, or null if the version is not rejected
     */
    public static function checkVersion(string $type, string $version): ?string
    {
        [$product, $number] = self::parseVersion($type, $version);
        if ($product === null || version_compare($number, self::TOLERATED_VERSIONS[$product] ?? self::MINIMUM_VERSIONS[$product], '>=')) {
            return null;
        }

        return sprintf('Part-DB requires at least %s %s, but your database server uses version %s.', $product, self::MINIMUM_VERSIONS[$product], $number);
    }

    /**
     * Checks if the given version is only tolerated, but not officially supported. See checkVersion() for the parameters.
     * @return string|null The warning, or null if the version is officially supported or rejected by checkVersion()
     */
    public static function checkToleratedVersion(string $type, string $version): ?string
    {
        [$product, $number] = self::parseVersion($type, $version);
        if ($product === null || version_compare($number, self::MINIMUM_VERSIONS[$product], '>=') || self::checkVersion($type, $version) !== null) {
            return null;
        }

        return sprintf('Your database server uses %s %s, which is not officially supported. It will probably work, but an update to version %s or newer is recommended.',
            $product, $number, self::MINIMUM_VERSIONS[$product]);
    }

    /**
     * @return array{key-of<self::MINIMUM_VERSIONS>, string}|array{null, null} The database server and its version number,
     * or null if there is no minimum version for it, or its version can not be determined
     */
    private static function parseVersion(string $type, string $version): array
    {
        //SQLite is part of PHP and has no minimum version
        if ($type !== 'mysql' && $type !== 'postgresql') {
            return [null, null];
        }

        //Some MariaDB servers prefix their version with 5.5.5- for compatibility reasons. PostgreSQL returns a text like
        //"PostgreSQL 14.2 on x86_64...", and only a major version for beta versions (e.g. 19beta1)
        if (preg_match('/^(?:5\.5\.5-)?\D*(\d+(?:\.\d+)*)/', $version, $matches) !== 1) {
            return [null, null];
        }

        $product = match (true) {
            $type === 'postgresql' => 'PostgreSQL',
            stripos($version, 'mariadb') !== false => 'MariaDB',
            default => 'MySQL',
        };

        return [$product, $matches[1]];
    }
}
