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


namespace App\Tests\Services\Doctrine;

use App\EventListener\CheckDatabaseVersionBeforeMigrationListener;
use App\Services\Doctrine\DatabaseVersionChecker;
use App\Services\Doctrine\DBInfoHelper;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Metadata\MigrationPlanList;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseVersionCheckerTest extends TestCase
{
    public static function supportedVersionsProvider(): \Iterator
    {
        yield ['mysql', '8.0.35-0ubuntu0.22.04.1'];
        yield ['mysql', '8.0'];
        yield ['mysql', '9.1.0'];
        yield ['mysql', '10.11.6-MariaDB-0+deb12u1'];
        yield ['mysql', '5.5.5-10.11.2-MariaDB'];
        yield ['mysql', '12.3.4-MariaDB'];
        //Not officially supported, but tolerated
        yield ['mysql', '10.7.1-MariaDB'];
        yield ['mysql', '5.5.5-10.10.7-MariaDB'];
        yield ['postgresql', 'PostgreSQL 12.0 on x86_64-pc-linux-gnu, compiled by gcc 8.3.0, 64-bit'];
        yield ['postgresql', 'PostgreSQL 12 on x86_64-pc-linux-gnu'];
        yield ['postgresql', 'PostgreSQL 19beta1 on x86_64-pc-linux-gnu'];
        //Do not block unknown formats
        yield ['mysql', 'unknown'];
        yield ['mysql', ''];
    }

    #[DataProvider('supportedVersionsProvider')]
    public function testSupportedVersions(string $type, string $version): void
    {
        self::assertNull(DatabaseVersionChecker::checkVersion($type, $version));
    }

    public static function unsupportedVersionsProvider(): \Iterator
    {
        yield ['mysql', '5.7.44-log', 'MySQL 8.0', '5.7.44'];
        yield ['mysql', '10.6.18-MariaDB-0ubuntu0.22.04.1', 'MariaDB 10.11', '10.6.18'];
        yield ['mysql', '5.5.5-10.4.14-MariaDB', 'MariaDB 10.11', '10.4.14'];
        yield ['postgresql', 'PostgreSQL 11.22 on x86_64-pc-linux-gnu, compiled by gcc 12.2.0, 64-bit', 'PostgreSQL 12', '11.22'];
    }

    #[DataProvider('unsupportedVersionsProvider')]
    public function testUnsupportedVersions(string $type, string $version, string $minimum, string $detected): void
    {
        $problem = DatabaseVersionChecker::checkVersion($type, $version);

        self::assertNotNull($problem);
        self::assertStringContainsString($minimum, $problem);
        self::assertStringContainsString($detected.'.', $problem);
    }

    public function testWarningForToleratedVersions(): void
    {
        foreach (['10.7.1-MariaDB' => '10.7.1', '5.5.5-10.10.7-MariaDB' => '10.10.7'] as $version => $detected) {
            $checker = $this->createChecker('mysql', $version);
            self::assertNull($checker->getProblem());
            self::assertStringContainsString('MariaDB '.$detected.', which is not officially supported', (string) $checker->getWarning());
            self::assertStringContainsString('version 10.11 or newer', (string) $checker->getWarning());
        }

        //No warning for supported versions, and for rejected ones, as these are already reported as problem
        foreach (['10.11.6-MariaDB', '8.0.35', '10.6.18-MariaDB', '5.7.44', 'unknown'] as $version) {
            self::assertNull($this->createChecker('mysql', $version)->getWarning(), $version);
        }
    }

    public function testSQLiteIsAlwaysSupported(): void
    {
        self::assertNull($this->createChecker('sqlite', '3.7.0')->getWarning());
        self::assertNull($this->createChecker('sqlite', '3.7.0')->getProblem());
    }

    public function testMigrationIsAbortedOnUnsupportedVersion(): void
    {
        $listener = new CheckDatabaseVersionBeforeMigrationListener($this->createChecker('mysql', '5.7.44'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MySQL 8.0');
        $listener->onMigrationsMigrating($this->createEvent(Direction::UP));
    }

    public function testDowngradeIsAllowedOnUnsupportedVersion(): void
    {
        $listener = new CheckDatabaseVersionBeforeMigrationListener($this->createChecker('mysql', '5.7.44'));

        $this->expectNotToPerformAssertions();
        $listener->onMigrationsMigrating($this->createEvent(Direction::DOWN));
    }

    private function createChecker(string $type, string $version): DatabaseVersionChecker
    {
        $helper = $this->createStub(DBInfoHelper::class);
        $helper->method('getDatabaseType')->willReturn($type);
        $helper->method('getDatabaseVersion')->willReturn($version);

        return new DatabaseVersionChecker($helper);
    }

    private function createEvent(string $direction): MigrationsEventArgs
    {
        return new MigrationsEventArgs($this->createStub(Connection::class), new MigrationPlanList([], $direction), new MigratorConfiguration());
    }
}
