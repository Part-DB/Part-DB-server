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

namespace App\Services\System;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Shivas\VersioningBundle\Service\VersionManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Manages Part-DB backups: creation, restoration, and listing.
 *
 * This service handles all backup-related operations and can be used
 * by the Update Manager, CLI commands, or other services.
 */
readonly class BackupManager
{
    private const BACKUP_DIR = 'var/backups';

    /**
     * Drops everything in the current schema, as the dump can only be restored into an empty one. Tables that were added
     * after the backup must be dropped too, otherwise later migrations would fail to create them again.
     * The schema itself is kept, as it often belongs to another user. Objects of extensions are kept too.
     */
    private const POSTGRESQL_CLEAR_SCHEMA = <<<'SQL'
        SET lock_timeout = '60s';
        DO $$
        DECLARE statement text;
        BEGIN
            FOR statement IN
                SELECT drops.sql FROM (
                    --The sequences of identity columns can only be dropped together with their table, so drop the tables first
                    SELECT CASE relkind WHEN 'S' THEN 1 ELSE 0 END AS position, 'pg_class'::regclass AS catalog, oid, relnamespace AS namespace, format('DROP %s IF EXISTS %I.%I CASCADE',
                        CASE relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END,
                        current_schema(), relname) AS sql
                        FROM pg_class WHERE relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
                    UNION ALL
                    SELECT 2, 'pg_proc'::regclass, oid, pronamespace, format('DROP ROUTINE IF EXISTS %I.%I(%s) CASCADE',
                        current_schema(), proname, pg_get_function_identity_arguments(oid))
                        FROM pg_proc
                    UNION ALL
                    SELECT 3, 'pg_type'::regclass, oid, typnamespace, format('DROP TYPE IF EXISTS %I.%I CASCADE', current_schema(), typname)
                        FROM pg_type WHERE typtype IN ('e', 'd', 'r')
                    UNION ALL
                    SELECT 4, 'pg_collation'::regclass, oid, collnamespace, format('DROP COLLATION IF EXISTS %I.%I CASCADE', current_schema(), collname)
                        FROM pg_collation
                ) drops
                WHERE drops.namespace = current_schema()::regnamespace
                    AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = drops.catalog AND d.objid = drops.oid AND d.deptype = 'e')
                ORDER BY drops.position
            LOOP
                EXECUTE statement;
            END LOOP;
        END $$
        SQL;

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        private LoggerInterface $logger,
        private Filesystem $filesystem,
        private VersionManagerInterface $versionManager,
        private EntityManagerInterface $entityManager,
        private CommandRunHelper $commandRunHelper,
    ) {
    }

    /**
     * Get the backup directory path.
     */
    public function getBackupDir(): string
    {
        return $this->projectDir . '/' . self::BACKUP_DIR;
    }

    /**
     * Get the current version string for use in filenames.
     */
    private function getCurrentVersionString(): string
    {
        return $this->versionManager->getVersion()->toString();
    }

    /**
     * Create a backup before updating.
     *
     * @param string|null $targetVersion Optional target version for naming
     * @param string|null $prefix Optional prefix for the backup filename
     * @return string The path to the created backup file
     */
    public function createBackup(?string $targetVersion = null, ?string $prefix = 'backup'): string
    {
        $backupDir = $this->getBackupDir();

        if (!is_dir($backupDir)) {
            $this->filesystem->mkdir($backupDir, 0755);
        }

        $currentVersion = $this->getCurrentVersionString();

        // Build filename
        if ($targetVersion) {
            $targetVersionClean = preg_replace('/[^a-zA-Z0-9\.]/', '', $targetVersion);
            $backupFile = $backupDir . '/pre-update-v' . $currentVersion . '-to-' . $targetVersionClean . '-' . date('Y-m-d-His') . '.zip';
        } else {
            $backupFile = $backupDir . '/' . $prefix . '-v' . $currentVersion . '-' . date('Y-m-d-His') . '.zip';
        }

        $this->commandRunHelper->runCommand([
            'php', 'bin/console', 'partdb:backup',
            '--full',
            '--overwrite',
            $backupFile,
        ], 'Create backup', 600);

        $this->logger->info('Created backup', ['file' => $backupFile]);

        return $backupFile;
    }

    /**
     * Get list of backups, that are available, sorted by date descending.
     *
     * @return array<array{file: string, path: string, date: int, size: int}>
     */
    public function getBackups(): array
    {
        $backupDir = $this->getBackupDir();

        if (!is_dir($backupDir)) {
            return [];
        }

        $backups = [];
        foreach (glob($backupDir . '/*.zip') as $backupFile) {
            $backups[] = [
                'file' => basename($backupFile),
                'path' => $backupFile,
                'date' => filemtime($backupFile),
                'size' => filesize($backupFile),
            ];
        }

        // Sort by date descending
        usort($backups, static fn($a, $b) => $b['date'] <=> $a['date']);

        return $backups;
    }

    /**
     * Get details about a specific backup file.
     *
     * @param string $filename The backup filename
     * @return null|array{file: string, path: string, date: int, size: int, from_version: ?string, to_version: ?string, contains_database?: bool, contains_config?: bool, contains_attachments?: bool} Backup details or null if not found
     */
    public function getBackupDetails(string $filename): ?array
    {
        $backupDir = $this->getBackupDir();
        $backupPath = $backupDir . '/' . basename($filename);

        if (!file_exists($backupPath) || !str_ends_with($backupPath, '.zip')) {
            return null;
        }

        // Parse version info from filename: pre-update-v2.5.1-to-v2.5.0-2024-01-30-185400.zip
        $info = [
            'file' => basename($backupPath),
            'path' => $backupPath,
            'date' => filemtime($backupPath),
            'size' => filesize($backupPath),
            'from_version' => null,
            'to_version' => null,
        ];

        if (preg_match('/pre-update-v([\d.]+)-to-v?([\d.]+)-/', $filename, $matches)) {
            $info['from_version'] = $matches[1];
            $info['to_version'] = $matches[2];
        }

        // Check what the backup contains by reading the ZIP
        try {
            $zip = new \ZipArchive();
            if ($zip->open($backupPath) === true) {
                $info['contains_database'] = $zip->locateName('database.sql') !== false || $zip->locateName('var/app.db') !== false;
                $info['contains_config'] = $zip->locateName('.env.local') !== false || $zip->locateName('config/parameters.yaml') !== false;
                $info['contains_attachments'] = $this->containsAttachments($zip);
                $zip->close();
            }
        } catch (\Exception $e) {
            $this->logger->warning('Could not read backup ZIP contents', ['error' => $e->getMessage()]);
        }

        return $info;
    }

    /**
     * Check if the backup contains attachment files. The backups only contain entries for files, but not for folders.
     */
    private function containsAttachments(\ZipArchive $zip): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            //Ignore folders and the hidden files, which are part of Part-DB itself (e.g. .htaccess)
            if (preg_match('#^(public/media|uploads)/(.*/)?[^./][^/]*$#', $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete a backup file.
     *
     * @param string $filename The backup filename to delete
     * @return bool True if deleted successfully
     */
    public function deleteBackup(string $filename): bool
    {
        $backupDir = $this->getBackupDir();
        $backupPath = $backupDir . '/' . basename($filename);

        if (!file_exists($backupPath) || !str_ends_with($backupPath, '.zip')) {
            return false;
        }

        try {
            $this->filesystem->remove($backupPath);
            $this->logger->info('Deleted backup', ['file' => $filename]);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to delete backup', ['file' => $filename, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Restore from a backup file.
     *
     * @param string $filename The backup filename to restore
     * @param bool $restoreDatabase Whether to restore the database
     * @param bool $restoreConfig Whether to restore config files
     * @param bool $restoreAttachments Whether to restore attachments
     * @param callable|null $onProgress Callback for progress updates
     * @return array{success: bool, steps: array, error: ?string}
     */
    public function restoreBackup(
        string $filename,
        bool $restoreDatabase = true,
        bool $restoreConfig = false,
        bool $restoreAttachments = false,
        ?callable $onProgress = null
    ): array {
        $steps = [];
        $startTime = microtime(true);

        $log = function (string $step, string $message, bool $success, ?float $duration = null) use (&$steps, $onProgress): void {
            $entry = [
                'step' => $step,
                'message' => $message,
                'success' => $success,
                'timestamp' => (new \DateTime())->format('c'),
                'duration' => $duration,
            ];
            $steps[] = $entry;
            $this->logger->info('[Restore] ' . $step . ': ' . $message, ['success' => $success]);

            if ($onProgress) {
                $onProgress($entry);
            }
        };

        try {
            // Validate backup file
            $backupDir = $this->getBackupDir();
            $backupPath = $backupDir . '/' . basename($filename);

            if (!file_exists($backupPath)) {
                throw new \RuntimeException('Backup file not found: ' . $filename);
            }

            $stepStart = microtime(true);

            // Step 1: Extract backup to temp directory
            // It contains secrets and the whole database, so other users of the system must not be able to read it
            $tempDir = sys_get_temp_dir() . '/partdb_restore_' . bin2hex(random_bytes(8));
            $this->filesystem->mkdir($tempDir, 0700);

            $zip = new \ZipArchive();
            if ($zip->open($backupPath) !== true) {
                throw new \RuntimeException('Could not open backup ZIP file');
            }
            $zip->extractTo($tempDir);
            $zip->close();
            $log('extract', 'Extracted backup to temporary directory', true, microtime(true) - $stepStart);

            // Step 2: Restore database if requested and present
            if ($restoreDatabase) {
                $stepStart = microtime(true);
                $this->restoreDatabaseFromBackup($tempDir);
                $log('database', 'Restored database', true, microtime(true) - $stepStart);
            }

            // Step 3: Restore config files if requested and present
            if ($restoreConfig) {
                $stepStart = microtime(true);
                $this->restoreConfigFromBackup($tempDir);
                $log('config', 'Restored configuration files', true, microtime(true) - $stepStart);
            }

            // Step 4: Restore attachments if requested and present
            if ($restoreAttachments) {
                $stepStart = microtime(true);
                $this->restoreAttachmentsFromBackup($tempDir);
                $log('attachments', 'Restored attachments', true, microtime(true) - $stepStart);
            }

            // Step 5: Clean up temp directory
            $stepStart = microtime(true);
            $this->filesystem->remove($tempDir);
            $log('cleanup', 'Cleaned up temporary files', true, microtime(true) - $stepStart);

            $totalDuration = microtime(true) - $startTime;
            $log('complete', sprintf('Restore completed successfully in %.1f seconds', $totalDuration), true);

            return [
                'success' => true,
                'steps' => $steps,
                'error' => null,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('Restore failed: ' . $e->getMessage(), [
                'exception' => $e,
                'file' => $filename,
            ]);

            // Try to clean up
            try {
                if (isset($tempDir) && is_dir($tempDir)) {
                    $this->filesystem->remove($tempDir);
                }
            } catch (\Throwable $cleanupError) {
                $this->logger->error('Cleanup after failed restore also failed', ['error' => $cleanupError->getMessage()]);
            }

            return [
                'success' => false,
                'steps' => $steps,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Restore database from backup.
     */
    private function restoreDatabaseFromBackup(string $tempDir): void
    {
        // Get database connection params from Doctrine
        $connection = $this->entityManager->getConnection();
        $params = $connection->getParams();
        $platform = $connection->getDatabasePlatform();

        // Check for SQL dump (MySQL/PostgreSQL)
        $sqlFile = $tempDir . '/database.sql';
        if (file_exists($sqlFile)) {

            if ($platform instanceof AbstractMySQLPlatform) {
                // Use the command line client to import - need to use shell to handle input redirection
                // MariaDB deprecated the "mysql" name, so use the client matching the server, if it is installed
                [$preferred, $fallback] = $platform instanceof MariaDBPlatform ? ['mariadb', 'mysql'] : ['mysql', 'mariadb'];
                $finder = new ExecutableFinder();
                $mysqlCmd = escapeshellarg($finder->find($preferred) ?? $finder->find($fallback) ?? $preferred);

                // Pass the password via an option file, as command line arguments are visible to other users.
                // (With the MYSQL_PWD environment variable, MariaDB would not verify the server certificate anymore)
                if (isset($params['password']) && $params['password']) {
                    //Only readable by the current user, and deleted automatically when the handle goes out of scope
                    $credentials = tmpfile();
                    fwrite($credentials, "[client]\npassword=\"" . addcslashes($params['password'], "\\\"\n\r") . "\"\n");
                    //This must be the first argument
                    $mysqlCmd .= ' --defaults-extra-file=' . escapeshellarg(stream_get_meta_data($credentials)['uri']);
                }

                if (isset($params['host'])) {
                    $mysqlCmd .= ' -h ' . escapeshellarg($params['host']);
                }
                if (isset($params['port'])) {
                    $mysqlCmd .= ' -P ' . escapeshellarg((string)$params['port']);
                }
                if (isset($params['user'])) {
                    $mysqlCmd .= ' -u ' . escapeshellarg($params['user']);
                }
                if (isset($params['dbname'])) {
                    $mysqlCmd .= ' ' . escapeshellarg($params['dbname']);
                }
                $mysqlCmd .= ' < ' . escapeshellarg($sqlFile);

                // Execute using shell
                $process = Process::fromShellCommandline($mysqlCmd, $this->projectDir, null, null, 300);
                $process->run();

                if (!$process->isSuccessful()) {
                    throw new \RuntimeException('MySQL import failed: ' . $process->getErrorOutput());
                }
            } elseif ($platform instanceof PostgreSQLPlatform) {
                $this->restorePostgreSQLDump($connection, $sqlFile);
            } else {
                throw new \RuntimeException('Unsupported database platform for restore');
            }

            return;
        }

        // Check for SQLite database file
        $sqliteFile = $tempDir . '/var/app.db';
        if (file_exists($sqliteFile)) {
            // Use the actual configured SQLite path from Doctrine, not a hardcoded path
            $targetDb = $params['path'] ?? $this->projectDir . '/var/app.db';
            $this->filesystem->copy($sqliteFile, $targetDb, true);
            return;
        }

        throw new \RuntimeException('The backup does not contain a database!');
    }

    /**
     * Replaces the content of the PostgreSQL database with the given dump. This is done in one transaction, so the
     * database stays unchanged, if the dump can not be restored completely.
     */
    private function restorePostgreSQLDump(Connection $connection, string $sqlFile): void
    {
        $params = $connection->getParams();
        $this->disableUnsupportedDumpSettings($connection, $sqlFile);
        //The tables can not be dropped, while our own connection still uses them
        $connection->close();

        //Without ON_ERROR_STOP psql ignores all errors, and reports success even if nothing was restored
        $command = ['psql', '--no-psqlrc', '--quiet', '--set=ON_ERROR_STOP=1', '--single-transaction'];
        foreach (['host' => '--host', 'port' => '--port', 'user' => '--username', 'dbname' => '--dbname'] as $param => $option) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $command[] = $option.'='.$params[$param];
            }
        }
        array_push($command, '--command='.self::POSTGRESQL_CLEAR_SCHEMA, '--file='.$sqlFile);

        $env = isset($params['password']) && $params['password'] ? ['PGPASSWORD' => $params['password']] : null;
        $process = new Process($command, $this->projectDir, $env, null, 300);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException('PostgreSQL import failed: ' . $process->getErrorOutput());
        }
    }

    /**
     * Newer versions of pg_dump write settings to the start of the dump, that older servers do not know (e.g.
     * transaction_timeout, which was added in PostgreSQL 17). They are not needed, so comment them out.
     */
    private function disableUnsupportedDumpSettings(Connection $connection, string $sqlFile): void
    {
        $supported = $connection->fetchFirstColumn('SELECT name FROM pg_settings');

        $handle = fopen($sqlFile, 'rb+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the database dump!');
        }

        try {
            $position = 0;
            //The settings are written before the first object is created
            while (($line = fgets($handle)) !== false && !str_starts_with($line, 'CREATE ')) {
                $next = ftell($handle);
                if (preg_match('/^SET (\w+) = /', $line, $matches) === 1 && !in_array($matches[1], $supported, true)) {
                    fseek($handle, $position);
                    fwrite($handle, '--');
                    fseek($handle, $next);
                }
                $position = $next;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Restore config files from backup.
     */
    private function restoreConfigFromBackup(string $tempDir): void
    {
        // Restore .env.local
        $envLocal = $tempDir . '/.env.local';
        if (file_exists($envLocal)) {
            $this->filesystem->copy($envLocal, $this->projectDir . '/.env.local', true);
        }

        // Restore config/parameters.yaml
        $parametersYaml = $tempDir . '/config/parameters.yaml';
        if (file_exists($parametersYaml)) {
            $this->filesystem->copy($parametersYaml, $this->projectDir . '/config/parameters.yaml', true);
        }

        // Restore config/banner.md
        $bannerMd = $tempDir . '/config/banner.md';
        if (file_exists($bannerMd)) {
            $this->filesystem->copy($bannerMd, $this->projectDir . '/config/banner.md', true);
        }

        // Restore the custom KiCad lists
        foreach (['public/kicad/footprints_custom.txt', 'public/kicad/symbols_custom.txt'] as $file) {
            if (file_exists($tempDir . '/' . $file)) {
                $this->filesystem->copy($tempDir . '/' . $file, $this->projectDir . '/' . $file, true);
            }
        }
    }

    /**
     * Restore attachments from backup.
     */
    private function restoreAttachmentsFromBackup(string $tempDir): void
    {
        // Restore public/media
        $publicMedia = $tempDir . '/public/media';
        if (is_dir($publicMedia)) {
            $this->filesystem->mirror($publicMedia, $this->projectDir . '/public/media', null, ['override' => true]);
        }

        // Restore uploads
        $uploads = $tempDir . '/uploads';
        if (is_dir($uploads)) {
            $target = $this->projectDir . '/uploads';
            //Older backups can contain a copy of the database there, which must not replace the current one
            $files = (new Finder())->in($uploads)->ignoreDotFiles(false)->ignoreVCS(false)
                ->filter(fn (SplFileInfo $file): bool => !SQLiteDatabaseFile::matches($this->entityManager->getConnection(),
                    $target . '/' . $file->getRelativePathname()));
            $this->filesystem->mirror($uploads, $target, $files, ['override' => true]);
        }
    }
}
