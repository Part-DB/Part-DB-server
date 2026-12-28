<?php

declare(strict_types=1);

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

namespace App\Tests\Migrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261119120000;
use DoctrineMigrations\Version20261228120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AlternativeNamesMigrationTest extends TestCase
{
    private const TABLES = ['categories', 'footprints', 'manufacturers', 'suppliers', 'storelocations', 'measurement_units',
        'attachment_types', 'part_custom_states', 'groups', 'currencies', 'projects'];

    private Connection $connection;

    public static function setUpBeforeClass(): void
    {
        //The migrations are not part of the autoloader
        require_once __DIR__.'/../../migrations/Version20261119120000.php';
        require_once __DIR__.'/../../migrations/Version20261228120000.php';
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement(sprintf(
                'CREATE TABLE "%s" (id INTEGER PRIMARY KEY, comment CLOB NOT NULL, id_preview_attachment INTEGER DEFAULT NULL, alternative_names CLOB DEFAULT NULL)',
                $table
            ));
        }
    }

    public function testNamesSurviveUpAndDown(): void
    {
        $long = str_repeat('ä', 300);
        $this->connection->insert('categories', ['id' => 1, 'comment' => 'Old comment', 'alternative_names' => 'Zeta, Alpha,'.$long.',']);
        $this->connection->insert('categories', ['id' => 2, 'comment' => '', 'alternative_names' => null]);
        $this->connection->insert('groups', ['id' => 1, 'comment' => '', 'alternative_names' => 'Group']);

        $this->migrate(Version20261119120000::class, 'up');
        $this->migrate(Version20261228120000::class, 'up');

        $short = str_repeat('ä', 255);
        $this->assertSame(['Zeta', 'Alpha', $short], $this->getNames(0));
        $this->assertSame(['Group'], $this->getNames(8));
        //The full name is not lost
        $comment = $this->connection->fetchOne('SELECT comment FROM categories WHERE id = 1');
        $this->assertStringStartsWith('Old comment', $comment);
        $this->assertStringContainsString($long, $comment);
        $this->assertSame('', $this->connection->fetchOne('SELECT comment FROM categories WHERE id = 2'));

        foreach (self::TABLES as $table) {
            $this->assertNotContains('alternative_names', $this->getColumns($table));
        }

        $this->migrate(Version20261228120000::class, 'down');
        $this->assertSame('Zeta,Alpha,'.$short.',', $this->connection->fetchOne('SELECT alternative_names FROM categories WHERE id = 1'));
        $this->assertNull($this->connection->fetchOne('SELECT alternative_names FROM categories WHERE id = 2'));
        $this->assertSame('Group,', $this->connection->fetchOne('SELECT alternative_names FROM "groups" WHERE id = 1'));

        $this->migrate(Version20261119120000::class, 'down');
        $this->migrate(Version20261119120000::class, 'up');
        $this->assertSame(['Zeta', 'Alpha', $short], $this->getNames(0));
    }

    public function testAlreadyRemovedColumnIsIgnored(): void
    {
        $this->connection->executeStatement('ALTER TABLE projects DROP COLUMN alternative_names');
        $this->migrate(Version20261228120000::class, 'up');
        $this->assertNotContains('alternative_names', $this->getColumns('categories'));
    }

    /**
     * @param class-string<AbstractMultiPlatformMigration> $class
     */
    private function migrate(string $class, string $direction): void
    {
        $migration = new $class($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $direction === 'up' ? $migration->postUp(new Schema()) : $migration->postDown(new Schema());
    }

    private function getNames(int $type): array
    {
        return $this->connection->fetchFirstColumn('SELECT name FROM alternative_names WHERE type = ? ORDER BY element_id, sort_index', [$type]);
    }

    private function getColumns(string $table): array
    {
        return array_column($this->connection->fetchAllAssociative(sprintf('PRAGMA table_info("%s")', $table)), 'name');
    }
}
