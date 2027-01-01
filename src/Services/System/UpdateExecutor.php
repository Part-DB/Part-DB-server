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

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Handles the execution of Part-DB updates with safety mechanisms.
 *
 * This service should primarily be used from CLI commands, not web requests,
 * due to the long-running nature of updates and permission requirements.
 *
 * For web requests, use startBackgroundUpdate() method.
 */
class UpdateExecutor
{
    private const LOCK_FILE = 'var/update.lock';
    private const MAINTENANCE_FILE = 'var/maintenance.flag';
    private const UPDATE_LOG_DIR = 'var/log/updates';
    private const PROGRESS_FILE = 'var/update_progress.json';
    private const BACKGROUND_LOG_FILE = 'var/log/update-background.log';

    /** @var int The time in seconds, after which a lock is stale if we do not know that its process still runs */
    private const LOCK_TTL = 3600;
    /** @var int The time in seconds, after which a lock is always stale (the PID could belong to another process now) */
    private const LOCK_MAX_TTL = 3 * 3600;
    /** @var int The time in seconds, after which the progress of an update is not shown anymore */
    private const PROGRESS_TTL = 1800;
    /** @var int The time in seconds, which the background process has to begin with the update */
    private const START_TIMEOUT = 300;

    /** @var array<array{step: string, message: string, success: bool, timestamp: string, duration: ?float}> */
    private array $steps = [];

    private ?string $currentLogFile = null;

    /** @var bool True if this process holds the update lock. Only then it may change the state of the running operation */
    private bool $ownsLock = false;

    /** @var bool True if this process enabled the maintenance mode, and not the administrator */
    private bool $ownsMaintenance = false;

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $project_dir,
        private readonly LoggerInterface $logger,
        private readonly Filesystem $filesystem,
        private readonly InstallationTypeDetector $installationTypeDetector,
        private readonly UpdateChecker $updateChecker,
        private readonly BackupManager $backupManager,
        private readonly CommandRunHelper $commandRunHelper,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debugMode = false,
    ) {
    }

    /**
     * Get the current version string for use in filenames.
     */
    private function getCurrentVersionString(): string
    {
        return $this->updateChecker->getCurrentVersionString();
    }

    /**
     * Check if an update is currently in progress.
     */
    public function isLocked(): bool
    {
        // Check if lock is stale
        $lockData = $this->getLockInfo();
        if ($lockData === null) {
            return false;
        }

        if ($lockData && isset($lockData['started_at'])) {
            $startedAt = new \DateTime($lockData['started_at']);
            $now = new \DateTime();
            $diff = $now->getTimestamp() - $startedAt->getTimestamp();

            //Large updates can take longer than the normal limit, so keep the lock as long as the update still runs.
            //Processes of the webserver live longer than the operation, so their PID says nothing
            $stillRunning = ($lockData['sapi'] ?? null) === 'cli' && $this->isProcessRunning((int) ($lockData['pid'] ?? 0));

            if ($diff > ($stillRunning ? self::LOCK_MAX_TTL : self::LOCK_TTL)) {
                $this->logger->warning('Found stale update lock, removing it');
                $this->releaseLock();
                return false;
            }
        }

        return true;
    }

    /**
     * Check if the process with the given PID is running.
     * @return bool|null Null if this can not be determined on this system
     */
    private function isProcessRunning(int $pid): ?bool
    {
        if ($pid <= 0) {
            return null;
        }

        if (function_exists('posix_kill')) {
            //1 = EPERM: The process exists, but belongs to another user
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }

        return is_dir('/proc/self') ? is_dir('/proc/'.$pid) : null;
    }

    /**
     * Check if another process currently runs an update or restore.
     */
    private function isLockedByOther(): bool
    {
        return !$this->ownsLock && $this->isLocked();
    }

    /**
     * Get lock information, or null if not locked.
     * @return null|array{started_at: string, pid: int, user: string}
     */
    public function getLockInfo(): ?array
    {
        $lockFile = $this->project_dir . '/' . self::LOCK_FILE;

        if (!file_exists($lockFile)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($lockFile), true);

        //The lock file is created before its content is written, so it counts as lock even without (valid) content
        return is_array($data) ? $data : [
            'started_at' => date('c', @filemtime($lockFile) ?: time()),
            'pid' => 0,
            'user' => 'unknown',
        ];
    }

    /**
     * Check if maintenance mode is enabled.
     */
    public function isMaintenanceMode(): bool
    {
        return file_exists($this->project_dir . '/' . self::MAINTENANCE_FILE);
    }

    /**
     * Get maintenance mode information.
     * @return null|array{enabled_at: string, reason: string}
     */
    public function getMaintenanceInfo(): ?array
    {
        $maintenanceFile = $this->project_dir . '/' . self::MAINTENANCE_FILE;

        if (!file_exists($maintenanceFile)) {
            return null;
        }

        //The maintenance mode is also active, if the file has no (valid) content
        $data = json_decode((string) @file_get_contents($maintenanceFile), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Acquire an exclusive lock for the update process.
     */
    public function acquireLock(): bool
    {
        if ($this->isLocked()) {
            return false;
        }

        $lockFile = $this->project_dir . '/' . self::LOCK_FILE;
        $lockDir = dirname($lockFile);

        if (!is_dir($lockDir)) {
            $this->filesystem->mkdir($lockDir);
        }

        $lockData = [
            'started_at' => (new \DateTime())->format('c'),
            'pid' => getmypid(),
            'sapi' => PHP_SAPI,
            'user' => get_current_user(),
        ];

        //Mode x fails if the file already exists, so only one of multiple processes can get the lock
        $handle = @fopen($lockFile, 'xb');
        if ($handle === false) {
            if (file_exists($lockFile)) {
                return false;
            }
            throw new \RuntimeException('Could not create the lock file ' . $lockFile);
        }
        $this->ownsLock = true;
        fwrite($handle, json_encode($lockData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        fclose($handle);

        return true;
    }

    /**
     * Release the update lock.
     */
    public function releaseLock(): void
    {
        $lockFile = $this->project_dir . '/' . self::LOCK_FILE;

        if (file_exists($lockFile)) {
            $this->filesystem->remove($lockFile);
        }
        $this->ownsLock = false;
    }

    /**
     * Enable maintenance mode to block user access during update.
     */
    public function enableMaintenanceMode(string $reason = 'Update in progress'): void
    {
        $this->writeMaintenanceFile($reason, false);
    }

    /**
     * @param  bool  $automatic  True if the maintenance mode belongs to an update or restore
     */
    private function writeMaintenanceFile(string $reason, bool $automatic): void
    {
        $maintenanceFile = $this->project_dir . '/' . self::MAINTENANCE_FILE;
        $maintenanceDir = dirname($maintenanceFile);

        if (!is_dir($maintenanceDir)) {
            $this->filesystem->mkdir($maintenanceDir);
        }

        $data = [
            'enabled_at' => (new \DateTime())->format('c'),
            'reason' => $reason,
            'automatic' => $automatic,
        ];

        $this->filesystem->dumpFile($maintenanceFile, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    /**
     * Enable the maintenance mode for an update or restore. If the administrator has already enabled it manually, it is
     * left untouched.
     * @return bool True if the maintenance mode was enabled, false if it was already enabled manually
     */
    private function beginMaintenance(string $reason): bool
    {
        //The flag of an earlier operation, which crashed or could not be rolled back, is taken over
        if ($this->isMaintenanceMode() && ($this->getMaintenanceInfo()['automatic'] ?? false) !== true) {
            return false;
        }

        $this->writeMaintenanceFile($reason, true);
        $this->ownsMaintenance = true;

        return true;
    }

    /**
     * Disable the maintenance mode, if it was enabled by beginMaintenance().
     * @return bool True if the maintenance mode was disabled, false if it was enabled manually and therefore stays active
     */
    private function endMaintenance(): bool
    {
        if (!$this->ownsMaintenance) {
            return false;
        }

        $this->disableMaintenanceMode();
        $this->ownsMaintenance = false;

        return true;
    }

    /**
     * Disable maintenance mode.
     */
    public function disableMaintenanceMode(): void
    {
        $maintenanceFile = $this->project_dir . '/' . self::MAINTENANCE_FILE;

        if (file_exists($maintenanceFile)) {
            $this->filesystem->remove($maintenanceFile);
        }
    }

    /**
     * Reset PHP OPcache for the web server process.
     *
     * OPcache in PHP-FPM is separate from CLI. After updating code files,
     * PHP-FPM may still serve stale cached bytecode, causing constructor
     * mismatches and 500 errors. This method creates a temporary PHP script
     * in the public directory, invokes it via HTTP to reset OPcache in the
     * web server context, then removes the script.
     *
     * @return bool Whether OPcache was successfully reset
     */
    private function resetOpcache(): bool
    {
        $token = bin2hex(random_bytes(16));
        $resetScript = $this->project_dir . '/public/_opcache_reset_' . $token . '.php';

        try {
            // Create a temporary PHP script that resets OPcache
            $scriptContent = '<?php '
                . 'if (function_exists("opcache_reset")) { opcache_reset(); echo "OK"; } '
                . 'else { echo "NO_OPCACHE"; } '
                . '@unlink(__FILE__);';

            $this->filesystem->dumpFile($resetScript, $scriptContent);

            // Try to invoke it via HTTP on localhost
            $urls = [
                'http://127.0.0.1/_opcache_reset_' . $token . '.php',
                'http://localhost/_opcache_reset_' . $token . '.php',
            ];

            $success = false;
            foreach ($urls as $url) {
                try {
                    $context = stream_context_create([
                        'http' => [
                            'timeout' => 5,
                            'ignore_errors' => true,
                        ],
                    ]);

                    $response = @file_get_contents($url, false, $context);
                    if ($response === 'OK') {
                        $this->logger->info('OPcache reset via ' . $url);
                        $success = true;
                        break;
                    }
                } catch (\Throwable $e) {
                    // Try next URL
                    continue;
                }
            }

            if (!$success) {
                $this->logger->info('OPcache reset via HTTP not available, trying CLI fallback');
                // CLI opcache_reset() only affects CLI, but try anyway
                if (function_exists('opcache_reset')) {
                    opcache_reset();
                }
            }

            return $success;
        } catch (\Throwable $e) {
            $this->logger->warning('OPcache reset failed: ' . $e->getMessage());
            return false;
        } finally {
            // Ensure the temp script is removed
            if (file_exists($resetScript)) {
                @unlink($resetScript);
            }
        }
    }

    /**
     * Validate that we can perform an update.
     *
     * @return array{valid: bool, errors: array<string>}
     */
    public function validateUpdatePreconditions(): array
    {
        $errors = [];

        // Check installation type
        $installType = $this->installationTypeDetector->detect();
        if (!$installType->supportsAutoUpdate()) {
            $errors[] = $this->translator->trans('update_manager.error.installation_type_not_supported', [
                '%type%' => $installType->getLabel(),
            ]);
        }

        // Docker installations are updated via Watchtower - skip Git/Composer/Yarn checks
        if ($installType === InstallationType::DOCKER) {
            // Only check if already locked
            if ($this->isLocked()) {
                $lockInfo = $this->getLockInfo();
                $errors[] = $this->translator->trans('update_manager.error.locked', [
                    '%date%' => $lockInfo['started_at'] ?? '?',
                ]);
            }

            return [
                'valid' => empty($errors),
                'errors' => $errors,
            ];
        }

        // Check for Git installation
        if ($installType === InstallationType::GIT) {
            // Check if git is available
            $process = new Process(['git', '--version']);
            $process->run();
            if (!$process->isSuccessful()) {
                $errors[] = $this->translator->trans('update_manager.error.git_missing');
            }

            // Check for local changes
            $process = new Process(['git', 'status', '--porcelain'], $this->project_dir);
            $process->run();
            if (!empty(trim($process->getOutput()))) {
                $errors[] = $this->translator->trans('update_manager.error.local_changes');
            }
        }

        // Check if composer is available
        $process = new Process(['composer', '--version']);
        $process->run();
        if (!$process->isSuccessful()) {
            $errors[] = $this->translator->trans('update_manager.error.composer_missing');
        }

        // Check if PHP CLI is available
        $process = new Process(['php', '--version']);
        $process->run();
        if (!$process->isSuccessful()) {
            $errors[] = $this->translator->trans('update_manager.error.php_missing');
        }

        // Check if yarn is available (for frontend assets)
        $process = new Process(['yarn', '--version']);
        $process->run();
        if (!$process->isSuccessful()) {
            $errors[] = $this->translator->trans('update_manager.error.yarn_missing');
        }

        // Check write permissions
        $testDirs = ['var', 'vendor', 'public'];
        foreach ($testDirs as $dir) {
            $fullPath = $this->project_dir . '/' . $dir;
            if (is_dir($fullPath) && !is_writable($fullPath)) {
                $errors[] = $this->translator->trans('update_manager.error.not_writable', ['%dir%' => $dir]);
            }
        }

        // Check if already locked
        if ($this->isLocked()) {
            $lockInfo = $this->getLockInfo();
            $errors[] = $this->translator->trans('update_manager.error.locked', [
                '%date%' => $lockInfo['started_at'] ?? '?',
            ]);
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Execute the update to a specific version.
     *
     * @param string $targetVersion The target version/tag to update to (e.g., "v2.6.0")
     * @param bool $createBackup Whether to create a backup before updating
     * @param callable|null $onProgress Callback for progress updates
     *
     * @return array{success: bool, steps: array, rollback_tag: ?string, rolled_back: bool, error: ?string, log_file: ?string, duration: float}
     */
    public function executeUpdate(
        string $targetVersion,
        bool $createBackup = true,
        ?callable $onProgress = null
    ): array {
        $this->steps = [];
        $rollbackTag = null;
        $backupFile = null;
        $codeChanged = false;
        $migrationsStarted = false;
        $rolledBack = false;
        $error = null;
        $startTime = microtime(true);

        // Initialize log file
        $this->initializeLogFile($targetVersion);

        $log = function (string $step, string $message, bool $success = true, ?float $duration = null) use ($onProgress): void {
            $entry = [
                'step' => $step,
                'message' => $message,
                'success' => $success,
                'timestamp' => (new \DateTime())->format('c'),
                'duration' => $duration,
            ];

            $this->steps[] = $entry;
            $this->writeToLogFile($entry);
            $this->logger->info("Update [{$step}]: {$message}", ['success' => $success]);

            if ($onProgress) {
                $onProgress($entry);
            }
        };

        try {
            //git would interpret this as an option
            if (str_starts_with($targetVersion, '-')) {
                throw new \InvalidArgumentException('Invalid target version: ' . $targetVersion);
            }

            // Validate preconditions
            $validation = $this->validateUpdatePreconditions();
            if (!$validation['valid']) {
                throw new \RuntimeException('Precondition check failed: ' . implode('; ', $validation['errors']));
            }

            // Step 1: Acquire lock
            $stepStart = microtime(true);
            if (!$this->acquireLock()) {
                throw new \RuntimeException('Could not acquire update lock. Another update may be in progress.');
            }
            $log('lock', 'Acquired exclusive update lock', true, microtime(true) - $stepStart);

            // Step 2: Enable maintenance mode
            $stepStart = microtime(true);
            $log('maintenance', $this->beginMaintenance('Updating to ' . $targetVersion)
                ? 'Enabled maintenance mode' : 'Maintenance mode was already enabled manually', true, microtime(true) - $stepStart);

            // Step 3: Create rollback point with version info
            $stepStart = microtime(true);
            $currentVersion = $this->getCurrentVersionString();
            $targetVersionClean = preg_replace('/[^a-zA-Z0-9\.]/', '', $targetVersion);
            $rollbackTag = 'pre-update-v' . $currentVersion . '-to-' . $targetVersionClean . '-' . date('Y-m-d-His');
            $this->runCommand(['git', 'tag', $rollbackTag], 'Create rollback tag');
            $log('rollback_tag', 'Created rollback tag: ' . $rollbackTag, true, microtime(true) - $stepStart);

            // Step 4: Create backup (optional)
            if ($createBackup) {
                $stepStart = microtime(true);
                $backupFile = $this->backupManager->createBackup($targetVersion);
                $log('backup', 'Created backup: ' . basename($backupFile), true, microtime(true) - $stepStart);
            }

            // Step 5: Fetch from remote
            $stepStart = microtime(true);
            $this->runCommand(['git', 'fetch', '--tags', '--force', 'origin'], 'Fetch from origin', 120);
            $log('fetch', 'Fetched latest changes and tags from origin', true, microtime(true) - $stepStart);

            // Step 6: Checkout target version
            $stepStart = microtime(true);
            $codeChanged = true;
            $this->runCommand(['git', 'checkout', $targetVersion], 'Checkout version');
            $log('checkout', 'Checked out version: ' . $targetVersion, true, microtime(true) - $stepStart);

            // Step 7: Install PHP dependencies
            $stepStart = microtime(true);
            $this->installComposerDependencies('Install PHP dependencies');
            $log('composer', 'Installed/updated PHP dependencies', true, microtime(true) - $stepStart);

            // Step 8: Install frontend dependencies
            $stepStart = microtime(true);
            $this->runCommand([
                'yarn', 'install',
                '--frozen-lockfile',
                '--non-interactive',
            ], 'Install frontend dependencies', 600);
            $log('yarn_install', 'Installed frontend dependencies', true, microtime(true) - $stepStart);

            // Step 9: Build frontend assets
            $stepStart = microtime(true);
            $this->runCommand([
                'yarn', 'build',
            ], 'Build frontend assets', 600);
            $log('yarn_build', 'Built frontend assets', true, microtime(true) - $stepStart);

            // Step 10: Run database migrations
            $stepStart = microtime(true);
            $migrationsStarted = true;
            $this->runCommand([
                'php', 'bin/console', 'doctrine:migrations:migrate',
                '--no-interaction',
                '--allow-no-migration',
            ], 'Run migrations', 300);
            $log('migrations', 'Database migrations completed', true, microtime(true) - $stepStart);

            // Step 11: Clear cache
            $stepStart = microtime(true);
            $this->runCommand([
                'php', 'bin/console', 'cache:pool:clear', '--all',
                '--env=prod',
                '--no-interaction',
            ], 'Clear cache', 120);
            $log('cache_clear', 'Cleared application cache', true, microtime(true) - $stepStart);

            // Step 12: Warm up cache
            $stepStart = microtime(true);
            $this->runCommand([
                'php', 'bin/console', 'cache:warmup',
                '--env=prod',
            ], 'Warmup cache', 120);
            $log('cache_warmup', 'Warmed up application cache', true, microtime(true) - $stepStart);

            // Step 13: Reset OPcache (if available)
            $stepStart = microtime(true);
            $opcacheResult = $this->resetOpcache();
            $log('opcache_reset', $opcacheResult
                ? 'Reset PHP OPcache for web server'
                : 'OPcache reset skipped (not available or not needed)',
                true, microtime(true) - $stepStart);

            // Step 14: Disable maintenance mode
            $stepStart = microtime(true);
            $log('maintenance_off', $this->endMaintenance()
                ? 'Disabled maintenance mode' : 'Maintenance mode stays active, as it was enabled manually', true, microtime(true) - $stepStart);

            // Step 15: Release lock
            $stepStart = microtime(true);
            $this->releaseLock();

            $totalDuration = microtime(true) - $startTime;
            $log('complete', sprintf('Update completed successfully in %.1f seconds', $totalDuration), true, microtime(true) - $stepStart);

            return [
                'success' => true,
                'steps' => $this->steps,
                'rollback_tag' => $rollbackTag,
                'rolled_back' => false,
                'error' => null,
                'log_file' => $this->currentLogFile,
                'duration' => $totalDuration,
            ];

        } catch (\Throwable $e) { //Also catch errors, as the code of the application was maybe replaced while it runs
            $error = $e->getMessage();
            $log('error', 'Update failed: ' . $error, false);

            // Attempt rollback. If the update failed before the checkout, then there is nothing to roll back
            if ($codeChanged) {
                try {
                    $this->runCommand(['git', 'checkout', $rollbackTag], 'Rollback');
                    $log('rollback', 'Rolled back to: ' . $rollbackTag, true);

                    // Re-run composer install after rollback
                    $this->installComposerDependencies('Reinstall dependencies after rollback');
                    $log('rollback_composer', 'Reinstalled PHP dependencies after rollback', true);

                    // Re-run yarn install after rollback
                    $this->runCommand([
                        'yarn', 'install',
                        '--frozen-lockfile',
                        '--non-interactive',
                    ], 'Reinstall frontend dependencies after rollback', 600);
                    $log('rollback_yarn_install', 'Reinstalled frontend dependencies after rollback', true);

                    // Re-run yarn build after rollback
                    $this->runCommand([
                        'yarn', 'build',
                    ], 'Rebuild frontend assets after rollback', 600);
                    $log('rollback_yarn_build', 'Rebuilt frontend assets after rollback', true);

                    // Clear cache after rollback
                    $this->runCommand([
                        'php', 'bin/console', 'cache:pool:clear', '--all',
                        '--env=prod',
                    ], 'Clear cache after rollback', 120);
                    $log('rollback_cache', 'Cleared cache after rollback', true);

                    // Reset OPcache after rollback
                    $this->resetOpcache();
                    $rolledBack = true;
                } catch (\Throwable $rollbackError) {
                    $log('rollback_failed', 'Rollback failed: ' . $rollbackError->getMessage(), false);
                    $error .= ' The rollback failed too: ' . $rollbackError->getMessage()
                        . '. Maintenance mode stays active, as the installation is probably incomplete. Repair it and then run'
                        . ' "php bin/console partdb:maintenance-mode --disable".';
                }

                if ($migrationsStarted) {
                    $log('rollback_database', 'The database was maybe already migrated to the new version, which is not rolled back automatically. '
                        . ($backupFile !== null
                            ? 'If you encounter problems, restore the database from the backup ' . basename($backupFile)
                            : 'If you encounter problems, restore the database from a backup'), false);
                }
            }

            // Clean up. If we did not get the lock, then another update or restore is running, which must not be disturbed
            if ($this->ownsLock) {
                if (!$codeChanged || $rolledBack) {
                    $this->endMaintenance();
                } elseif ($this->ownsMaintenance) {
                    //Users must not work with a half updated installation
                    $this->writeMaintenanceFile('An update failed and could not be rolled back. Please contact your administrator.', true);
                    $this->ownsMaintenance = false;
                }
                $this->releaseLock();
            }

            return [
                'success' => false,
                'steps' => $this->steps,
                'rollback_tag' => $rollbackTag,
                'rolled_back' => $rolledBack,
                'error' => $error,
                'log_file' => $this->currentLogFile,
                'duration' => microtime(true) - $startTime,
            ];
        }
    }

    private function installComposerDependencies(string $description): void
    {
        $command = ['composer', 'install', '--no-interaction', '--no-progress'];
        if (!$this->debugMode) { //The dev dependencies are required in debug mode
            array_push($command, '--no-dev', '--optimize-autoloader');
        }

        $this->runCommand($command, $description, 600);
    }

    /**
     * Run a shell command with proper error handling.
     */
    private function runCommand(array $command, string $description, int $timeout = 120): string
    {
        return $this->commandRunHelper->runCommand($command, $description, $timeout);
    }

    /**
     * Initialize the log file for this update.
     */
    private function initializeLogFile(string $targetVersion): void
    {
        $logDir = $this->project_dir . '/' . self::UPDATE_LOG_DIR;

        if (!is_dir($logDir)) {
            $this->filesystem->mkdir($logDir, 0755);
        }

        // Include version numbers in log filename: update-v2.5.1-to-v2.6.0-2024-01-30-185400.log
        $currentVersion = $this->getCurrentVersionString();
        $targetVersionClean = preg_replace('/[^a-zA-Z0-9\.]/', '', $targetVersion);
        $this->currentLogFile = $logDir . '/update-v' . $currentVersion . '-to-' . $targetVersionClean . '-' . date('Y-m-d-His') . '.log';

        $header = sprintf(
            "Part-DB Update Log\n" .
            "==================\n" .
            "Started: %s\n" .
            "From Version: %s\n" .
            "Target Version: %s\n" .
            "==================\n\n",
            date('Y-m-d H:i:s'),
            $currentVersion,
            $targetVersion
        );

        file_put_contents($this->currentLogFile, $header);
    }

    /**
     * Write an entry to the log file.
     */
    private function writeToLogFile(array $entry): void
    {
        if (!$this->currentLogFile) {
            return;
        }

        $line = sprintf(
            "[%s] %s: %s%s\n",
            $entry['timestamp'],
            strtoupper($entry['step']),
            $entry['message'],
            $entry['duration'] ? sprintf(' (%.2fs)', $entry['duration']) : ''
        );

        file_put_contents($this->currentLogFile, $line, FILE_APPEND);
    }

    /**
     * Get list of update log files.
     * @return array{file: string, path: string, date: int, size: int}[]
     */
    public function getUpdateLogs(): array
    {
        $logDir = $this->project_dir . '/' . self::UPDATE_LOG_DIR;

        if (!is_dir($logDir)) {
            return [];
        }

        $logs = [];
        foreach (glob($logDir . '/update-*.log') as $logFile) {
            $logs[] = [
                'file' => basename($logFile),
                'path' => $logFile,
                'date' => filemtime($logFile),
                'size' => filesize($logFile),
            ];
        }

        // Sort by date descending
        usort($logs, static fn($a, $b) => $b['date'] <=> $a['date']);

        return $logs;
    }


    /**
     * Delete a specific update log file.
     */
    public function deleteLog(string $filename): bool
    {
        // Validate filename pattern for security
        if (!preg_match('/^update-[\w.\-]+\.log$/', $filename)) {
            $this->logger->warning('Attempted to delete invalid log filename: ' . $filename);
            return false;
        }

        $logPath = $this->project_dir . '/' . self::UPDATE_LOG_DIR . '/' . basename($filename);

        if (!file_exists($logPath)) {
            return false;
        }

        try {
            $this->filesystem->remove($logPath);
            $this->logger->info('Deleted update log: ' . $filename);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to delete update log: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Restore from a backup file with maintenance mode and cache clearing.
     *
     * This wraps BackupManager::restoreBackup with additional safety measures
     * like lock acquisition, maintenance mode, and cache operations.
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
        $this->steps = [];
        $startTime = microtime(true);

        $log = function (string $step, string $message, bool $success, ?float $duration = null) use ($onProgress): void {
            $entry = [
                'step' => $step,
                'message' => $message,
                'success' => $success,
                'timestamp' => (new \DateTime())->format('c'),
                'duration' => $duration,
            ];
            $this->steps[] = $entry;
            $this->logger->info('[Restore] ' . $step . ': ' . $message, ['success' => $success]);

            if ($onProgress) {
                $onProgress($entry);
            }
        };

        $migrationsStarted = false;

        try {
            $stepStart = microtime(true);

            // Step 1: Acquire lock
            if (!$this->acquireLock()) {
                throw new \RuntimeException('Could not acquire lock. Another operation may be in progress.');
            }
            $log('lock', 'Acquired exclusive restore lock', true, microtime(true) - $stepStart);

            // Step 2: Enable maintenance mode
            $stepStart = microtime(true);
            $log('maintenance', $this->beginMaintenance('Restoring from backup...')
                ? 'Enabled maintenance mode' : 'Maintenance mode was already enabled manually', true, microtime(true) - $stepStart);

            // Step 3: Delegate to BackupManager for core restoration
            $stepStart = microtime(true);
            $result = $this->backupManager->restoreBackup(
                $filename,
                $restoreDatabase,
                $restoreConfig,
                $restoreAttachments,
                function ($entry) use ($log) {
                    // Forward progress from BackupManager
                    $log($entry['step'], $entry['message'], $entry['success'], $entry['duration'] ?? null);
                }
            );

            if (!$result['success']) {
                throw new \RuntimeException($result['error'] ?? 'Restore failed');
            }

            // Step 4: Clear cache
            $stepStart = microtime(true);
            $this->runCommand(['php', 'bin/console', 'cache:clear', '--no-warmup'], 'Clear cache');
            $log('cache_clear', 'Cleared application cache', true, microtime(true) - $stepStart);

            // Step 5: The backup can be older than the installed version, so bring the database up to date
            if ($restoreDatabase) {
                $stepStart = microtime(true);
                $migrationsStarted = true;
                $this->runCommand([
                    'php', 'bin/console', 'doctrine:migrations:migrate',
                    '--no-interaction',
                    '--allow-no-migration',
                ], 'Run migrations', 300);
                $migrationsStarted = false;
                $log('migrations', 'Database migrations completed', true, microtime(true) - $stepStart);
            }

            // Step 6: Warm up cache
            $stepStart = microtime(true);
            $this->runCommand(['php', 'bin/console', 'cache:warmup'], 'Warm up cache');
            $log('cache_warmup', 'Warmed up application cache', true, microtime(true) - $stepStart);

            // Step 7: Reset OPcache
            $stepStart = microtime(true);
            $this->resetOpcache();
            $log('opcache_reset', 'Reset PHP OPcache', true, microtime(true) - $stepStart);

            // Step 8: Disable maintenance mode
            $stepStart = microtime(true);
            $log('maintenance_off', $this->endMaintenance()
                ? 'Disabled maintenance mode' : 'Maintenance mode stays active, as it was enabled manually', true, microtime(true) - $stepStart);

            // Step 9: Release lock
            $this->releaseLock();

            $totalDuration = microtime(true) - $startTime;
            $log('complete', sprintf('Restore completed successfully in %.1f seconds', $totalDuration), true);

            return [
                'success' => true,
                'steps' => $this->steps,
                'error' => null,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('Restore failed: ' . $e->getMessage(), [
                'exception' => $e,
                'file' => $filename,
            ]);

            $error = $e->getMessage();

            // Try to clean up
            try {
                //If we did not get the lock, then another update or restore is running, which must not be disturbed
                if ($this->ownsLock) {
                    if ($migrationsStarted && $this->ownsMaintenance) {
                        //The restored database was maybe only partly migrated, so users must not work with it
                        $this->writeMaintenanceFile('A restore failed and could not be completed. Please contact your administrator.', true);
                        $this->ownsMaintenance = false;
                        $error .= ' The database was restored, but migrating it failed, so it may be incomplete. Maintenance mode stays active.'
                            . ' Fix the problem, run "php bin/console doctrine:migrations:migrate" and then'
                            . ' "php bin/console partdb:maintenance-mode --disable".';
                    } else {
                        $this->endMaintenance();
                    }
                    $this->releaseLock();
                }
            } catch (\Throwable $cleanupError) {
                $this->logger->error('Cleanup after failed restore also failed', ['error' => $cleanupError->getMessage()]);
            }

            return [
                'success' => false,
                'steps' => $this->steps,
                'error' => $error,
            ];
        }
    }

    /**
     * Get the path to the progress file.
     */
    public function getProgressFilePath(): string
    {
        return $this->project_dir . '/' . self::PROGRESS_FILE;
    }

    /**
     * Save progress to file for web UI polling.
     * @param array{status: string, target_version: string, create_backup: bool, started_at: string, current_step: int, total_steps: int, step_name: string, step_message: string, steps: array, error: ?string} $progress
     */
    private function saveProgress(array $progress): void
    {
        $progressFile = $this->getProgressFilePath();
        $progressDir = dirname($progressFile);

        if (!is_dir($progressDir)) {
            $this->filesystem->mkdir($progressDir);
        }

        $progress['updated_at'] = (new \DateTime())->format('c');

        $this->filesystem->dumpFile($progressFile, json_encode($progress, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    /**
     * Get current update progress from file.
     * @return null|array{status: string, target_version: string, create_backup: bool, started_at: string, current_step: int, total_steps: int, step_name: string, step_message: string, steps: array, error: ?string}
     */
    public function getProgress(): ?array
    {
        $data = $this->readProgressFile();
        if ($data === null) {
            return null;
        }

        //As long as an update is running, its progress is valid, no matter how long a single step takes
        if ($this->isLocked()) {
            return $data;
        }

        $age = time() - (int) strtotime($data['updated_at'] ?? $data['started_at'] ?? 'now');
        if ($age > self::PROGRESS_TTL) {
            $this->clearProgress();
            return null;
        }

        //The background process has ended (or hangs) without ever beginning with the update
        if (($data['status'] ?? null) === 'starting'
            && ($age > self::START_TIMEOUT || $this->isProcessRunning((int) ($data['pid'] ?? 0)) === false)) {
            //The process could have changed the progress in the meantime
            $data = $this->readProgressFile();
            if (($data['status'] ?? null) === 'starting') {
                $data['status'] = 'failed';
                $data['error'] = $this->translator->trans('update_manager.error.start_failed', ['%log%' => self::BACKGROUND_LOG_FILE]);
                $this->saveProgress($data);
            }
        }

        return $data;
    }

    private function readProgressFile(): ?array
    {
        $progressFile = $this->getProgressFilePath();
        if (!file_exists($progressFile)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($progressFile), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Clear progress file.
     */
    public function clearProgress(): void
    {
        $progressFile = $this->getProgressFilePath();

        if (file_exists($progressFile)) {
            $this->filesystem->remove($progressFile);
        }
    }

    /**
     * Check if an update is currently starting or running (based on progress file).
     */
    public function isUpdateRunning(): bool
    {
        $progress = $this->getProgress();

        if (!$progress) {
            return false;
        }

        return in_array($progress['status'] ?? null, ['starting', 'running'], true);
    }

    /**
     * Start the update process in the background.
     * Returns the process ID (or 1 if it is unknown), or null on failure.
     */
    public function startBackgroundUpdate(string $targetVersion, bool $createBackup = true): ?int
    {
        // Validate first
        $validation = $this->validateUpdatePreconditions();
        if (!$validation['valid']) {
            $this->logger->error('Update validation failed', ['errors' => $validation['errors']]);
            return null;
        }

        if ($this->isUpdateRunning()) {
            $this->logger->error('Another update is already starting or running');
            return null;
        }

        // Initialize progress file
        $this->saveProgress([
            'status' => 'starting',
            'target_version' => $targetVersion,
            'create_backup' => $createBackup,
            'started_at' => (new \DateTime())->format('c'),
            'current_step' => 0,
            'total_steps' => $this->getStepCount($createBackup),
            'step_name' => 'initializing',
            'step_message' => 'Starting update process...',
            'steps' => [],
            'error' => null,
        ]);

        // Build the command to run in background
        // Use 'php' from PATH as PHP_BINARY might point to php-fpm
        $consolePath = $this->project_dir . '/bin/console';
        $logFile = $this->project_dir . '/' . self::BACKGROUND_LOG_FILE;

        // Ensure log directory exists
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            $this->filesystem->mkdir($logDir, 0755);
        }

        //If we are on Windows, we cannot use nohup
        if (PHP_OS_FAMILY === 'Windows') {
            $command = sprintf(
                'start /B php %s partdb:update %s --force --no-interaction -- %s >> %s 2>&1',
                escapeshellarg($consolePath),
                $createBackup ? '' : '--no-backup',
                escapeshellarg($targetVersion),
                escapeshellarg($logFile)
            );
        } else { //Unix like platforms should be able to use nohup
            // Use nohup to properly detach the process from the web request
            // The process will continue running even after the PHP request ends
            $command = sprintf(
                'nohup php %s partdb:update %s --force --no-interaction -- %s >> %s 2>&1 & echo $!', //Returns the PID
                escapeshellarg($consolePath),
                $createBackup ? '' : '--no-backup',
                escapeshellarg($targetVersion),
                escapeshellarg($logFile)
            );
        }

        $this->logger->info('Starting background update', [
            'command' => $command,
            'target_version' => $targetVersion,
        ]);

        // Execute in background using shell_exec for proper detachment
        // shell_exec with & runs the command in background

        //@php-ignore-next-line We really need to use shell_exec here
        $output = shell_exec($command);

        //Remember the PID, so that we notice if the process ends without beginning with the update
        $pid = (int) trim((string) $output);
        $progress = $this->readProgressFile();
        if ($pid > 0 && ($progress['status'] ?? null) === 'starting') {
            $progress['pid'] = $pid;
            $this->saveProgress($progress);
        }

        // Give it a moment to start
        usleep(500000); // 500ms

        $progress = $this->getProgress();
        if (($progress['status'] ?? null) === 'failed') {
            $this->logger->error('Background update could not be started', ['error' => $progress['error'] ?? null]);
            return null;
        }

        $this->logger->info('Background update started');
        return $pid > 0 ? $pid : 1;
    }

    /**
     * The number of steps executeUpdate() reports, if everything works.
     */
    private function getStepCount(bool $createBackup): int
    {
        return $createBackup ? 15 : 14;
    }

    /**
     * Execute update with progress file updates for web UI.
     * This is called by the CLI command and updates the progress file.
     */
    public function executeUpdateWithProgress(
        string $targetVersion,
        bool $createBackup = true,
        ?callable $onProgress = null
    ): array {
        $totalSteps = $this->getStepCount($createBackup);
        $currentStep = 0;

        //Do not append to the progress of an earlier update
        if (!$this->isLockedByOther() && ($this->getProgress()['status'] ?? null) !== 'starting') {
            $this->clearProgress();
        }

        $updateProgress = function (string $stepName, string $message, bool $success = true) use (&$currentStep, $totalSteps, $targetVersion, $createBackup): void {
            if ($this->isLockedByOther()) {
                return;
            }

            $currentStep++;
            $progress = $this->getProgress() ?? [
                'status' => 'running',
                'target_version' => $targetVersion,
                'create_backup' => $createBackup,
                'started_at' => (new \DateTime())->format('c'),
                'steps' => [],
            ];

            $progress['current_step'] = $currentStep;
            $progress['total_steps'] = max($totalSteps, $currentStep); //A rollback adds more steps
            $progress['step_name'] = $stepName;
            $progress['step_message'] = $message;
            $progress['status'] = 'running';
            $progress['steps'][] = [
                'step' => $stepName,
                'message' => $message,
                'success' => $success,
                'timestamp' => (new \DateTime())->format('c'),
            ];

            $this->saveProgress($progress);
        };

        // Wrap the existing executeUpdate with progress tracking
        $result = $this->executeUpdate($targetVersion, $createBackup, function ($entry) use ($updateProgress, $onProgress) {
            $updateProgress($entry['step'], $entry['message'], $entry['success']);

            if ($onProgress) {
                $onProgress($entry);
            }
        });

        //The progress file belongs to the update that is running
        if ($this->isLockedByOther()) {
            return $result;
        }

        // Update final status
        $finalProgress = $this->getProgress() ?? [];
        $finalProgress['status'] = $result['success'] ? 'completed' : 'failed';
        $finalProgress['completed_at'] = (new \DateTime())->format('c');
        $finalProgress['result'] = $result;
        $finalProgress['error'] = $result['error'];
        $this->saveProgress($finalProgress);

        return $result;
    }
}
