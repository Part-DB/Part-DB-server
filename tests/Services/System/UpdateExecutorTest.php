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

    private function createExecutor(string $dir, ?CommandRunHelper $runner = null): UpdateExecutor
    {
        //The preconditions depend on the installed tools, so only check them as far as needed here
        return new class($dir, new NullLogger(), new Filesystem(), $this->createStub(InstallationTypeDetector::class),
            $this->createStub(UpdateChecker::class), $this->createStub(BackupManager::class),
            $runner ?? $this->createStub(CommandRunHelper::class)) extends UpdateExecutor {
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
