<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Command;

use App\Command\BackupCommand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class BackupCommandTest extends TestCase
{
    private string $dir;
    private string|false $path;
    private ?string $env_path;

    protected function setUp(): void
    {
        $this->path = getenv('PATH');
        $this->env_path = $_ENV['PATH'] ?? null;
        $this->dir = sys_get_temp_dir().'/partdb_backup_command_'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir([$this->dir.'/bin', $this->dir.'/config']);
        file_put_contents($this->dir.'/config/parameters.yaml', 'parameters: []');
        file_put_contents($this->dir.'/config/banner.md', '');
    }

    protected function tearDown(): void
    {
        putenv($this->path === false ? 'PATH' : 'PATH='.$this->path);
        if ($this->env_path === null) {
            unset($_ENV['PATH']);
        } else {
            $_ENV['PATH'] = $this->env_path;
        }
        (new Filesystem())->remove($this->dir);
    }

    #[TestWith([0, Command::SUCCESS])]
    #[TestWith([1, Command::FAILURE])]
    public function testDatabaseDumpIsNotLeftInTheTempFolder(int $dumpExitCode, int $expected): void
    {
        //Replace pg_dump, so that the test does not need a database server
        file_put_contents($this->dir.'/bin/pg_dump', "#!/bin/sh\necho 'dump content'\nexit ".$dumpExitCode."\n");
        chmod($this->dir.'/bin/pg_dump', 0755);
        $_ENV['PATH'] = $this->dir.'/bin:'.$this->path;
        putenv('PATH='.$_ENV['PATH']);

        $before = $this->getDumps();
        $tester = $this->runCommand(['--database' => true]);

        self::assertSame($expected, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([], array_diff($this->getDumps(), $before));
        self::assertSame($expected === Command::SUCCESS, file_exists($this->dir.'/backup.zip'));
        if ($expected === Command::SUCCESS) {
            self::assertStringContainsString('dump content', $this->readFromBackup('database.sql'));
        }
    }

    public function testConfigBackupWorksWithoutCustomKicadLists(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand(['--config' => true])->getStatusCode());

        (new Filesystem())->dumpFile($this->dir.'/public/kicad/symbols_custom.txt', 'My:Symbol');
        self::assertSame(Command::SUCCESS, $this->runCommand(['--config' => true, '--overwrite' => true])->getStatusCode());
        self::assertSame('My:Symbol', $this->readFromBackup('public/kicad/symbols_custom.txt'));
    }

    public function testSQLiteBackupIsConsistentDuringWrites(): void
    {
        $database = $this->dir.'/live.db';
        $writer = new \PDO('sqlite:'.$database);
        $writer->exec('CREATE TABLE example (id INTEGER PRIMARY KEY, name TEXT); CREATE INDEX name ON example (name)');
        $writer->exec('WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c WHERE x < 5000) INSERT INTO example SELECT x, hex(randomblob(200)) FROM c');
        //These rows are only in the separate WAL file, and the last change is not committed yet
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec("INSERT INTO example VALUES (5001, 'new')");
        $writer->exec('BEGIN');
        $writer->exec('DELETE FROM example WHERE id < 100');

        self::assertSame(Command::SUCCESS, $this->runCommand(['--database' => true], $database)->getStatusCode());

        file_put_contents($this->dir.'/restored.db', $this->readFromBackup('var/app.db'));
        $restored = new \PDO('sqlite:'.$this->dir.'/restored.db');
        self::assertSame('ok', $restored->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame(5001, (int) $restored->query('SELECT COUNT(*) FROM example')->fetchColumn());
        self::assertSame([], $this->getDumps());
    }

    public function testBackupOnlyContainsNeededFiles(): void
    {
        $fs = new Filesystem();
        $needed = ['public/media/part/1/image.png', 'public/media/part/cache/image.png', 'public/media/.htaccess', 'uploads/part/1/datasheet.pdf', 'uploads/oauth_private.key'];
        foreach ([...$needed, 'public/media/cache/thumb/image.png', 'uploads/.automigration-backup/old.zip'] as $file) {
            $fs->dumpFile($this->dir.'/'.$file, 'content');
        }
        $database = $this->dir.'/uploads/app.db';
        (new \PDO('sqlite:'.$database))->exec('CREATE TABLE example (id INTEGER)');

        self::assertSame(Command::SUCCESS, $this->runCommand(['--full' => true], $database)->getStatusCode());

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->dir.'/backup.zip'));
        $files = array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1));
        $zip->close();
        self::assertEqualsCanonicalizing([...$needed, 'config/parameters.yaml', 'config/banner.md', 'var/app.db'], $files);
    }

    public function testMissingFilesAndFoldersDoNotPreventTheBackup(): void
    {
        unlink($this->dir.'/config/banner.md');
        $tester = $this->runCommand(['--config' => true, '--attachments' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('config/banner.md', $tester->getDisplay());
        self::assertSame('parameters: []', $this->readFromBackup('config/parameters.yaml'));
    }

    public function testMissingTargetFolderIsReported(): void
    {
        $tester = $this->runCommand(['output' => $this->dir.'/missing/backup.zip', '--config' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('does not exist', $tester->getDisplay());
    }

    private function runCommand(array $options, ?string $sqlite_path = null): CommandTester
    {
        if ($sqlite_path !== null) {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $sqlite_path]);
        } else {
            $connection = self::createStub(Connection::class);
            $connection->method('getParams')->willReturn(['host' => 'localhost', 'dbname' => 'test', 'user' => 'test', 'password' => 'test']);
            $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        }
        $em = self::createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $tester = new CommandTester(new BackupCommand($this->dir, $em));
        $tester->execute($options + ['output' => $this->dir.'/backup.zip']);

        return $tester;
    }

    private function readFromBackup(string $name): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->dir.'/backup.zip'));
        $content = $zip->getFromName($name);
        $zip->close();

        return (string) $content;
    }

    /**
     * @return string[]
     */
    private function getDumps(): array
    {
        return glob(sys_get_temp_dir().'/partdb_sql_dump*');
    }
}
