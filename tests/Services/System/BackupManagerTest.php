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

namespace App\Tests\Services\System;

use App\Services\System\BackupManager;
use App\Services\System\CommandRunHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Shivas\VersioningBundle\Service\VersionManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

final class BackupManagerTest extends KernelTestCase
{
    private ?BackupManager $backupManager = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->backupManager = self::getContainer()->get(BackupManager::class);
    }

    public function testGetBackupDir(): void
    {
        $backupDir = $this->backupManager->getBackupDir();

        // Should end with var/backups
        $this->assertStringEndsWith('var/backups', $backupDir);
    }

    public function testGetBackupsReturnsEmptyArrayWhenNoBackups(): void
    {
        // If there are no backups (or the directory doesn't exist), should return empty array
        $backups = $this->backupManager->getBackups();

        $this->assertIsArray($backups);
    }

    public function testGetBackupDetailsReturnsNullForNonExistentFile(): void
    {
        $details = $this->backupManager->getBackupDetails('non-existent-backup.zip');

        $this->assertNull($details);
    }

    public function testGetBackupDetailsReturnsNullForNonZipFile(): void
    {
        $details = $this->backupManager->getBackupDetails('not-a-zip.txt');

        $this->assertNull($details);
    }

    /**
     * Test that version parsing from filename works correctly.
     * This tests the regex pattern used in getBackupDetails.
     */
    public function testVersionParsingFromFilename(): void
    {
        // Test the regex pattern directly
        $filename = 'pre-update-v2.5.1-to-v2.6.0-2024-01-30-185400.zip';
        $matches = [];

        $result = preg_match('/pre-update-v([\d.]+)-to-v?([\d.]+)-/', $filename, $matches);

        $this->assertSame(1, $result);
        $this->assertSame('2.5.1', $matches[1]);
        $this->assertSame('2.6.0', $matches[2]);
    }

    public function testDeleteBackupReturnsFalseForNonExistentFile(): void
    {
        $this->assertFalse($this->backupManager->deleteBackup('non-existent.zip'));
    }

    public function testDeleteBackupReturnsFalseForNonZipFile(): void
    {
        $this->assertFalse($this->backupManager->deleteBackup('not-a-zip.txt'));
    }

    /**
     * Test version parsing with different filename formats.
     */
    public function testVersionParsingVariants(): void
    {
        // Without 'v' prefix on target version
        $filename1 = 'pre-update-v1.0.0-to-2.0.0-2024-01-30-185400.zip';
        preg_match('/pre-update-v([\d.]+)-to-v?([\d.]+)-/', $filename1, $matches1);
        $this->assertSame('1.0.0', $matches1[1]);
        $this->assertSame('2.0.0', $matches1[2]);

        // With 'v' prefix on target version
        $filename2 = 'pre-update-v1.0.0-to-v2.0.0-2024-01-30-185400.zip';
        preg_match('/pre-update-v([\d.]+)-to-v?([\d.]+)-/', $filename2, $matches2);
        $this->assertSame('1.0.0', $matches2[1]);
        $this->assertSame('2.0.0', $matches2[2]);
    }

    public function testRestoreConfigFiles(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $files = [
                '.env.local' => 'TEST=1',
                'config/parameters.yaml' => 'parameters: []',
                'config/banner.md' => 'Banner',
                'public/kicad/footprints_custom.txt' => 'My:Footprint',
                'public/kicad/symbols_custom.txt' => 'My:Symbol',
            ];
            $this->createBackup($dir, $files);

            $manager = $this->createManager($dir, self::createStub(EntityManagerInterface::class));
            $permissions = null;
            $result = $manager->restoreBackup('test.zip', false, true, false, function (array $step) use (&$permissions): void {
                if ($step['step'] === 'extract') {
                    foreach (glob(sys_get_temp_dir().'/partdb_restore_*', GLOB_ONLYDIR) as $folder) {
                        if (is_file($folder.'/.env.local') && file_get_contents($folder.'/.env.local') === 'TEST=1') {
                            $permissions = fileperms($folder) & 0777;
                        }
                    }
                }
            });

            self::assertNull($result['error']);
            self::assertSame(0700, $permissions);
            foreach ($files as $file => $content) {
                self::assertStringEqualsFile($dir.'/'.$file, $content);
            }
        });
    }

    public function testBackupDetailsDetectAttachments(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $manager = $this->createManager($dir, self::createStub(EntityManagerInterface::class));

            $expected = [
                'public/media/part/1/image.png' => true,
                'uploads/part/1/datasheet.pdf' => true,
                'uploads/file.txt' => true,
                //These files are always there, even if there are no attachments
                'public/media/.htaccess' => false,
                'uploads/.keep' => false,
                'database.sql' => false,
            ];
            foreach ($expected as $file => $contains_attachments) {
                $this->createBackup($dir, [$file => 'content']);
                self::assertSame($contains_attachments, $manager->getBackupDetails('test.zip')['contains_attachments'] ?? null, $file);
            }
        });
    }

    public function testRestoringAttachmentsDoesNotReplaceTheDatabase(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            (new Filesystem())->dumpFile($dir.'/uploads/app.db', 'current');
            $this->createBackup($dir, [
                'uploads/app.db' => 'old',
                'uploads/oauth_private.key' => 'key',
                'uploads/part/1/datasheet.pdf' => 'pdf',
            ]);

            $connection = self::createStub(Connection::class);
            $connection->method('getParams')->willReturn(['path' => $dir.'/uploads/app.db']);
            $entityManager = self::createStub(EntityManagerInterface::class);
            $entityManager->method('getConnection')->willReturn($connection);

            $result = $this->createManager($dir, $entityManager)->restoreBackup('test.zip', false, false, true);

            self::assertNull($result['error']);
            self::assertStringEqualsFile($dir.'/uploads/app.db', 'current');
            self::assertStringEqualsFile($dir.'/uploads/oauth_private.key', 'key');
            self::assertStringEqualsFile($dir.'/uploads/part/1/datasheet.pdf', 'pdf');
        });
    }

    public function testRestoreFailsIfBackupContainsNoDatabase(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $this->createBackup($dir, ['.env.local' => 'TEST=1']);

            $result = $this->createManager($dir, self::getContainer()->get(EntityManagerInterface::class))->restoreBackup('test.zip');
            self::assertFalse($result['success']);
            self::assertStringContainsString('does not contain a database', (string) $result['error']);
        });
    }

    /**
     * Uses a database of its own, as the restore runs outside the transaction of the test.
     */
    public function testRestorePostgreSQLDatabase(): void
    {
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $finder = new ExecutableFinder();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform || $finder->find('psql') === null) {
            self::markTestSkipped('Needs a PostgreSQL database and psql');
        }

        $params = array_diff_key($connection->getParams(), ['url' => null, 'dama.keep_static' => null, 'dama.connection_key' => null]);
        $admin = DriverManager::getConnection($params);
        $name = 'partdb_restore_'.bin2hex(random_bytes(4));
        $admin->executeStatement('CREATE DATABASE '.$name);
        $database = DriverManager::getConnection(['dbname' => $name] + $params);
        try {
            $database->executeStatement("CREATE TABLE example (id SERIAL PRIMARY KEY, name TEXT); INSERT INTO example (name) VALUES ('changed');
                CREATE TABLE newer (id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, example INT REFERENCES example (id)); CREATE VIEW example_view AS SELECT * FROM example;
                CREATE FUNCTION example_function(a INT) RETURNS INT LANGUAGE sql AS 'SELECT a'; CREATE TYPE example_type AS ENUM ('a');
                CREATE COLLATION example_collation (provider = icu, locale = 'en-u-kn-true')");

            $em = self::createStub(EntityManagerInterface::class);
            $em->method('getConnection')->willReturn($database);

            $dump = "SET unknown_setting_of_a_newer_version = 0;\nSET lock_timeout = 0;\nCREATE COLLATION public.example_collation (provider = icu, locale = 'en-u-kn-true');\n"
                ."CREATE TABLE public.example (id INT PRIMARY KEY, name TEXT);\nINSERT INTO public.example VALUES (1, 'original');\n";

            $this->inTemporaryProject(function (string $dir) use ($em, $database, $dump): void {
                $manager = $this->createManager($dir, $em);

                //A dump that can only be restored partly must not change anything
                $this->createBackup($dir, ['database.sql' => $dump.'INSERT INTO public.not_existing VALUES (1);']);
                $result = $manager->restoreBackup('test.zip');
                self::assertFalse($result['success']);
                self::assertStringContainsString('not_existing', (string) $result['error']);
                self::assertSame('changed', $database->fetchOne('SELECT name FROM example'));

                $this->createBackup($dir, ['database.sql' => $dump]);
                $result = $manager->restoreBackup('test.zip');
                self::assertNull($result['error']);
                self::assertSame('original', $database->fetchOne('SELECT name FROM example'));
                self::assertSame(['example'], $database->fetchFirstColumn("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'v', 'S')"));
            });
        } finally {
            $database->close();
            $admin->executeStatement('DROP DATABASE '.$name);
            $admin->close();
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function createBackup(string $dir, array $files): void
    {
        $zip = new \ZipArchive();
        $zip->open($dir.'/var/backups/test.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    private function createManager(string $dir, EntityManagerInterface $entityManager): BackupManager
    {
        return new BackupManager($dir, new NullLogger(), new Filesystem(), self::createStub(VersionManagerInterface::class),
            $entityManager, new CommandRunHelper($dir));
    }

    private function inTemporaryProject(callable $test): void
    {
        $dir = sys_get_temp_dir().'/partdb_backup_test_'.bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->mkdir($dir.'/var/backups');
        try {
            $test($dir);
        } finally {
            $filesystem->remove($dir);
        }
    }
}
