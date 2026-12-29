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

use App\Entity\UserSystem\ApiToken;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ApiTokenHashMigrationTest extends TestCase
{
    private Connection $connection;

    public static function setUpBeforeClass(): void
    {
        //The migrations are not part of the autoloader
        require_once __DIR__.'/../../migrations/Version20261229120000.php';
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $this->connection->insert('users', ['id' => 1]);
        //Creates the table in its old form
        $this->migrate('down', withTable: false);
    }

    public function testTokensAreHashed(): void
    {
        $first = 'tcp_'.str_repeat('0123456789abcdef', 4);
        $second = 'tcp_'.str_repeat('fedcba9876543210', 4);
        $this->connection->insert('api_tokens', ['id' => 3, 'user_id' => 1, 'name' => 'First', 'token' => $first, 'level' => 1, 'last_time_used' => '2026-01-02 03:04:05']);
        $this->connection->insert('api_tokens', ['id' => 7, 'user_id' => 1, 'name' => 'Second', 'token' => $second, 'level' => 4]);

        $this->migrate('up');

        $rows = $this->connection->fetchAllAssociativeIndexed('SELECT id, * FROM api_tokens');
        $this->assertSame([3, 7], array_keys($rows));
        $this->assertSame(ApiToken::hashToken($first), $rows[3]['token_hash']);
        $this->assertSame(ApiToken::hashToken($second), $rows[7]['token_hash']);
        $this->assertSame('tcp', $rows[3]['token_type']);
        $this->assertSame('cdef', $rows[3]['last_token_chars']);
        $this->assertSame('3210', $rows[7]['last_token_chars']);
        $this->assertSame('First', $rows[3]['name']);
        $this->assertSame('2026-01-02 03:04:05', $rows[3]['last_time_used']);
        $this->assertSame(4, $rows[7]['level']);
        $this->assertArrayNotHasKey('token', $rows[3]);
    }

    public function testHashesAreNotUsableAsTokensAfterDown(): void
    {
        $this->connection->insert('api_tokens', ['user_id' => 1, 'name' => 'Test', 'token' => 'tcp_test', 'level' => 1]);
        $this->migrate('up');
        $this->migrate('down');

        $this->assertSame([], $this->connection->fetchFirstColumn('SELECT token FROM api_tokens'));
    }

    private function migrate(string $direction, bool $withTable = true): void
    {
        $migration = new Version20261229120000($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            if (!$withTable && str_starts_with($query->getStatement(), 'DROP TABLE')) {
                continue;
            }
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
