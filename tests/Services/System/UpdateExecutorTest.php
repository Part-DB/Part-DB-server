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
use App\Services\System\InstallationTypeDetector;
use App\Services\System\UpdateChecker;
use App\Services\System\UpdateExecutor;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UpdateExecutorTest extends KernelTestCase
{
    private ?UpdateExecutor $updateExecutor = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->updateExecutor = self::getContainer()->get(UpdateExecutor::class);
    }

    public function testIsLockedReturnsFalseWhenNoLockFile(): void
    {
        // Initially there should be no lock
        // Note: This test assumes no concurrent update is running
        $isLocked = $this->updateExecutor->isLocked();

        $this->assertIsBool($isLocked);
    }

    public function testIsMaintenanceModeReturnsBool(): void
    {
        $isMaintenanceMode = $this->updateExecutor->isMaintenanceMode();

        $this->assertIsBool($isMaintenanceMode);
    }

    public function testGetLockInfoReturnsNullOrArray(): void
    {
        $lockInfo = $this->updateExecutor->getLockInfo();

        // Should be null when not locked, or array when locked
        $this->assertTrue($lockInfo === null || is_array($lockInfo));
    }

    public function testGetMaintenanceInfoReturnsNullOrArray(): void
    {
        $maintenanceInfo = $this->updateExecutor->getMaintenanceInfo();

        // Should be null when not in maintenance, or array when in maintenance
        $this->assertTrue($maintenanceInfo === null || is_array($maintenanceInfo));
    }

    public function testGetUpdateLogsReturnsArray(): void
    {
        $logs = $this->updateExecutor->getUpdateLogs();

        $this->assertIsArray($logs);
    }


    public function testValidateUpdatePreconditionsReturnsProperStructure(): void
    {
        $validation = $this->updateExecutor->validateUpdatePreconditions();

        $this->assertIsArray($validation);
        $this->assertArrayHasKey('valid', $validation);
        $this->assertArrayHasKey('errors', $validation);
        $this->assertIsBool($validation['valid']);
        $this->assertIsArray($validation['errors']);
    }

    public function testGetProgressFilePath(): void
    {
        $progressPath = $this->updateExecutor->getProgressFilePath();

        $this->assertIsString($progressPath);
        $this->assertStringEndsWith('var/update_progress.json', $progressPath);
    }

    public function testGetProgressReturnsNullOrArray(): void
    {
        $progress = $this->updateExecutor->getProgress();

        // Should be null when no progress file, or array when exists
        $this->assertTrue($progress === null || is_array($progress));
    }

    public function testIsUpdateRunningReturnsBool(): void
    {
        $isRunning = $this->updateExecutor->isUpdateRunning();

        $this->assertIsBool($isRunning);
    }

    public function testAcquireAndReleaseLock(): void
    {
        // First, ensure no lock exists
        if ($this->updateExecutor->isLocked()) {
            $this->updateExecutor->releaseLock();
        }

        // Acquire lock
        $acquired = $this->updateExecutor->acquireLock();
        $this->assertTrue($acquired);

        // Should be locked now
        $this->assertTrue($this->updateExecutor->isLocked());

        // Lock info should exist
        $lockInfo = $this->updateExecutor->getLockInfo();
        $this->assertIsArray($lockInfo);
        $this->assertArrayHasKey('started_at', $lockInfo);

        // Trying to acquire again should fail
        $acquiredAgain = $this->updateExecutor->acquireLock();
        $this->assertFalse($acquiredAgain);

        // Release lock
        $this->updateExecutor->releaseLock();

        // Should no longer be locked
        $this->assertFalse($this->updateExecutor->isLocked());
    }

    public function testDeleteLogRejectsInvalidFilename(): void
    {
        // Path traversal attempts should be rejected
        $this->assertFalse($this->updateExecutor->deleteLog('../../../etc/passwd'));
        $this->assertFalse($this->updateExecutor->deleteLog('malicious.txt'));
        $this->assertFalse($this->updateExecutor->deleteLog(''));
        // Must start with "update-"
        $this->assertFalse($this->updateExecutor->deleteLog('backup-v1.0.0.log'));
    }

    public function testDeleteLogReturnsFalseForNonExistentFile(): void
    {
        $this->assertFalse($this->updateExecutor->deleteLog('update-nonexistent-file.log'));
    }

    public function testDeleteLogDeletesExistingFile(): void
    {
        // Create a temporary log file in the update logs directory
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $logDir = $projectDir . '/var/log/updates';

        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        $testFile = 'update-test-delete-' . uniqid() . '.log';
        file_put_contents($logDir . '/' . $testFile, 'test log content');

        $this->assertTrue($this->updateExecutor->deleteLog($testFile));
        $this->assertFileDoesNotExist($logDir . '/' . $testFile);
    }

    public function testEnableAndDisableMaintenanceMode(): void
    {
        // First, ensure maintenance mode is off
        if ($this->updateExecutor->isMaintenanceMode()) {
            $this->updateExecutor->disableMaintenanceMode();
        }

        // Enable maintenance mode
        $this->updateExecutor->enableMaintenanceMode('Test maintenance');

        // Should be in maintenance mode now
        $this->assertTrue($this->updateExecutor->isMaintenanceMode());

        // Maintenance info should exist
        $maintenanceInfo = $this->updateExecutor->getMaintenanceInfo();
        $this->assertIsArray($maintenanceInfo);
        $this->assertArrayHasKey('reason', $maintenanceInfo);
        $this->assertEquals('Test maintenance', $maintenanceInfo['reason']);

        // Disable maintenance mode
        $this->updateExecutor->disableMaintenanceMode();

        // Should no longer be in maintenance mode
        $this->assertFalse($this->updateExecutor->isMaintenanceMode());
    }

    public function testFailedStartsDoNotDisturbARunningUpdate(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $running = $this->createExecutor($dir);
            self::assertTrue($running->acquireLock());
            $running->enableMaintenanceMode('Running update');
            file_put_contents($running->getProgressFilePath(), '{"status":"running"}');
            $lock = $running->getLockInfo();

            self::assertFalse($this->createExecutor($dir)->acquireLock());
            self::assertFalse($this->createExecutor($dir)->executeUpdateWithProgress('v99.0.0')['success']);
            self::assertFalse($this->createExecutor($dir)->restoreBackup('test.zip')['success']);

            self::assertSame($lock, $running->getLockInfo());
            self::assertSame('Running update', $running->getMaintenanceInfo()['reason'] ?? null);
            self::assertSame('{"status":"running"}', file_get_contents($running->getProgressFilePath()));

            $running->releaseLock();
            self::assertTrue($this->createExecutor($dir)->acquireLock());
        });
    }

    public function testLockWithoutContentIsRespected(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            touch($dir.'/var/update.lock');
            self::assertTrue($this->createExecutor($dir)->isLocked());
            self::assertFalse($this->createExecutor($dir)->acquireLock());

            //Stale locks are still removed
            touch($dir.'/var/update.lock', time() - 4000);
            self::assertTrue($this->createExecutor($dir)->acquireLock());
        });
    }

    public function testErrorsDuringUpdateAreRolledBack(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            $runner = $this->createStub(CommandRunHelper::class);
            $runner->method('runCommand')->willReturnCallback(static function (array $command) use (&$commands): string {
                $commands[] = implode(' ', $command);
                if (in_array('doctrine:migrations:migrate', $command, true)) {
                    throw new \Error('Class changed');
                }
                return '';
            });
            $executor = $this->createExecutor($dir, $runner);

            $result = $executor->executeUpdate('v99.0.0', false);

            self::assertFalse($result['success']);
            self::assertSame('Class changed', $result['error']);
            self::assertContains('git checkout '.$result['rollback_tag'], $commands);
            self::assertContains('rollback_database', array_column($result['steps'], 'step'));
            self::assertFalse($executor->isMaintenanceMode());
            self::assertFalse($executor->isLocked());
        });
    }

    public function testProgressNeverExceedsTheTotalSteps(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            foreach ([true, false] as $backup) {
                $executor = $this->createExecutor($dir);
                $last = null;
                $executor->executeUpdateWithProgress('v99.0.0', $backup, static function () use ($executor, &$last): void {
                    $last = $executor->getProgress();
                    self::assertLessThanOrEqual($last['total_steps'], $last['current_step']);
                });
                self::assertSame($last['total_steps'], $last['current_step']);
                //The steps of the previous update are not kept
                self::assertCount($last['total_steps'], $last['steps']);
            }
        });
    }

    public function testManuallyEnabledMaintenanceModeIsKept(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            $executor = $this->createExecutor($dir);
            $executor->enableMaintenanceMode('Manual');

            self::assertTrue($executor->executeUpdate('v99.0.0')['success']);
            self::assertSame('Manual', $executor->getMaintenanceInfo()['reason'] ?? null);

            $backupManager = $this->createStub(BackupManager::class);
            $backupManager->method('restoreBackup')->willReturn(['success' => false, 'steps' => [], 'error' => 'Broken']);
            $executor = $this->createExecutor($dir, $this->createRunner($commands, 'yarn build'), backupManager: $backupManager);
            self::assertFalse($executor->executeUpdate('v99.0.0')['success']);
            self::assertSame('Manual', $executor->getMaintenanceInfo()['reason'] ?? null);

            self::assertFalse($executor->restoreBackup('test.zip')['success']);
            self::assertSame('Manual', $executor->getMaintenanceInfo()['reason'] ?? null);
        });
    }

    public function testMaintenanceModeStaysActiveIfTheRollbackFails(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            $executor = $this->createExecutor($dir, $this->createRunner($commands, 'composer install'));
            $result = $executor->executeUpdate('v99.0.0');

            self::assertFalse($result['success']);
            self::assertFalse($result['rolled_back']);
            self::assertStringContainsString('partdb:maintenance-mode --disable', (string) $result['error']);
            self::assertTrue($executor->isMaintenanceMode());
            self::assertFalse($executor->isLocked());

            //The next successful update ends it
            $executor = $this->createExecutor($dir);
            self::assertTrue($executor->executeUpdate('v99.0.0')['success']);
            self::assertFalse($executor->isMaintenanceMode());
        });
    }

    public function testMaintenanceModeStaysActiveIfTheMigrationsOfARestoreFail(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            $backupManager = $this->createStub(BackupManager::class);
            $backupManager->method('restoreBackup')->willReturn(['success' => true, 'steps' => [], 'error' => null]);
            $executor = $this->createExecutor($dir, $this->createRunner($commands, 'doctrine:migrations:migrate'), backupManager: $backupManager);

            $result = $executor->restoreBackup('test.zip');

            self::assertFalse($result['success']);
            self::assertStringContainsString('partdb:maintenance-mode --disable', (string) $result['error']);
            self::assertTrue($executor->isMaintenanceMode());
            self::assertFalse($executor->isLocked());

            //A failure before the database was changed ends the maintenance mode again
            $executor->disableMaintenanceMode();
            $backupManager = $this->createStub(BackupManager::class);
            $backupManager->method('restoreBackup')->willReturn(['success' => false, 'steps' => [], 'error' => 'Broken']);
            $executor = $this->createExecutor($dir, backupManager: $backupManager);
            self::assertFalse($executor->restoreBackup('test.zip')['success']);
            self::assertFalse($executor->isMaintenanceMode());
        });
    }

    public function testNothingIsRolledBackBeforeTheCheckout(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            $executor = $this->createExecutor($dir, $this->createRunner($commands, 'git fetch'));
            $result = $executor->executeUpdate('v99.0.0');

            self::assertFalse($result['success']);
            self::assertFalse($result['rolled_back']);
            self::assertCount(2, $commands); //git tag and git fetch
            self::assertFalse($executor->isMaintenanceMode());
        });
    }

    public function testRollbackKeepsDevDependenciesInDebugMode(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            foreach ([true, false] as $debug) {
                $commands = [];
                $result = $this->createExecutor($dir, $this->createRunner($commands, 'doctrine:migrations'), $debug)->executeUpdate('v99.0.0');
                self::assertTrue($result['rolled_back']);

                $composer = array_values(array_filter($commands, static fn (string $command): bool => str_starts_with($command, 'composer')));
                self::assertCount(2, $composer);
                self::assertSame($composer[0], $composer[1]);
                self::assertSame(!$debug, str_contains($composer[0], '--no-dev'));
            }
        });
    }

    public function testVersionsLookingLikeOptionsAreRejected(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $commands = [];
            self::assertFalse($this->createExecutor($dir, $this->createRunner($commands))->executeUpdate('--force')['success']);
            self::assertSame([], $commands);
        });
    }

    public function testInvalidStateFilesAreIgnored(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $executor = $this->createExecutor($dir);
            touch($dir.'/var/maintenance.flag');
            touch($executor->getProgressFilePath());

            self::assertTrue($executor->isMaintenanceMode());
            self::assertNull($executor->getMaintenanceInfo());
            self::assertNull($executor->getProgress());
        });
    }

    public function testLongUpdatesKeepTheirLockAndProgress(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $executor = $this->createExecutor($dir);
            $writeLock = static fn (int $age, int|false $pid, string $sapi = 'cli') => file_put_contents($dir.'/var/update.lock',
                json_encode(['started_at' => date('c', time() - $age), 'pid' => $pid, 'sapi' => $sapi]));
            $progress = ['status' => 'running', 'started_at' => date('c', time() - 5000)];

            //The process still runs
            $writeLock(5000, getmypid());
            $this->writeProgress($executor, $progress);
            self::assertTrue($executor->isLocked());
            self::assertSame('running', $executor->getProgress()['status'] ?? null);

            //But not forever, as the PID could belong to another process now
            $writeLock(4 * 3600, getmypid());
            self::assertFalse($executor->isLocked());
            self::assertNull($executor->getProgress());

            //Webserver processes also run after the operation has ended
            $writeLock(5000, getmypid(), 'fpm-fcgi');
            self::assertFalse($executor->isLocked());

            //The process has ended
            $writeLock(5000, $this->getPidOfEndedProcess());
            self::assertFalse($executor->isLocked());
        });
    }

    public function testStartingUpdateCountsAsRunning(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $executor = $this->createExecutor($dir);
            $this->writeProgress($executor, ['status' => 'starting', 'started_at' => date('c'), 'pid' => getmypid()]);

            self::assertTrue($executor->isUpdateRunning());
            self::assertNull($executor->startBackgroundUpdate('v99.0.0'));
        });
    }

    public function testFailedStartIsNoticed(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $executor = $this->createExecutor($dir);

            $this->writeProgress($executor, ['status' => 'starting', 'started_at' => date('c'), 'pid' => $this->getPidOfEndedProcess()]);
            self::assertFalse($executor->isUpdateRunning());
            self::assertSame('failed', $executor->getProgress()['status'] ?? null);
            self::assertSame('update_manager.error.start_failed', $executor->getProgress()['error'] ?? null);

            //The PID is not known on all systems
            $this->writeProgress($executor, ['status' => 'starting', 'started_at' => date('c', time() - 60)]);
            self::assertTrue($executor->isUpdateRunning());
            $this->writeProgress($executor, ['status' => 'starting', 'started_at' => date('c', time() - 600)]);
            self::assertFalse($executor->isUpdateRunning());

            //There is no bin/console in the temporary folder, so the process fails immediately
            self::assertNull($executor->startBackgroundUpdate('v99.0.0'));
            self::assertSame('failed', $executor->getProgress()['status'] ?? null);
        });
    }

    public function testRestoreMigratesTheDatabase(): void
    {
        $this->inTemporaryProject(function (string $dir): void {
            $backupManager = $this->createStub(BackupManager::class);
            $backupManager->method('restoreBackup')->willReturn(['success' => true, 'steps' => [], 'error' => null]);

            foreach ([true, false] as $database) {
                $commands = [];
                $executor = $this->createExecutor($dir, $this->createRunner($commands), backupManager: $backupManager);
                self::assertTrue($executor->restoreBackup('test.zip', $database)['success']);
                self::assertSame($database, str_contains(implode("\n", $commands), 'doctrine:migrations:migrate'));
                self::assertFalse($executor->isMaintenanceMode());
            }
        });
    }

    private function getPidOfEndedProcess(): int
    {
        $process = new Process(['true']);
        $process->start();
        $pid = $process->getPid();
        $process->wait();

        return (int) $pid;
    }

    /**
     * Creates a runner, which records the commands and fails for all commands containing one of the given strings.
     */
    private function createRunner(array &$commands, string ...$failing): CommandRunHelper
    {
        $runner = $this->createStub(CommandRunHelper::class);
        $runner->method('runCommand')->willReturnCallback(static function (array $command) use (&$commands, $failing): string {
            $commands[] = implode(' ', $command);
            foreach ($failing as $needle) {
                if (str_contains(implode(' ', $command), $needle)) {
                    throw new \RuntimeException($needle.' failed');
                }
            }
            return '';
        });

        return $runner;
    }

    private function writeProgress(UpdateExecutor $executor, array $progress): void
    {
        file_put_contents($executor->getProgressFilePath(), json_encode($progress, JSON_THROW_ON_ERROR));
    }

    private function createExecutor(string $dir, ?CommandRunHelper $runner = null, bool $debug = false,
        ?BackupManager $backupManager = null): UpdateExecutor
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        //The preconditions depend on the installed tools, so only check them as far as needed here
        return new class($dir, new NullLogger(), new Filesystem(), $this->createStub(InstallationTypeDetector::class),
            $this->createStub(UpdateChecker::class), $backupManager ?? $this->createStub(BackupManager::class),
            $runner ?? $this->createStub(CommandRunHelper::class), $translator, $debug) extends UpdateExecutor {
            public function validateUpdatePreconditions(): array
            {
                return ['valid' => true, 'errors' => []];
            }
        };
    }

    private function inTemporaryProject(callable $test): void
    {
        $dir = sys_get_temp_dir().'/partdb_update_test_'.bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->mkdir([$dir.'/var', $dir.'/public']);
        try {
            $test($dir);
        } finally {
            $filesystem->remove($dir);
        }
    }
}
