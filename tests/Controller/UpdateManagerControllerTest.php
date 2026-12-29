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

namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use App\Services\System\BackupManager;
use App\Services\System\UpdateChecker;
use App\Services\System\UpdateExecutor;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group("slow")]
#[Group("DB")]
final class UpdateManagerControllerTest extends WebTestCase
{
    use CsrfTokenTestTrait;

    private function loginAsAdmin($client): void
    {
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $userRepository = $entityManager->getRepository(User::class);
        $user = $userRepository->findOneBy(['name' => 'admin']);

        if (!$user) {
            $this->markTestSkipped('Admin user not found');
        }

        $client->loginUser($user);
    }

    /**
     * Extract a CSRF token from the rendered update manager page.
     */
    private function getCsrfTokenFromPage($crawler, string $formAction): string
    {
        $form = $crawler->filter('form[action*="' . $formAction . '"]');
        if ($form->count() === 0) {
            $this->fail('Form with action containing "' . $formAction . '" not found on page');
        }

        return $form->filter('input[name="_token"]')->attr('value');
    }

    // ---- Authentication tests ----

    public function testIndexPageRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('GET', '/en/system/update-manager');

        // Should deny access (401 with HTTP Basic auth in test env)
        $this->assertResponseStatusCodeSame(401);
    }

    public function testIndexPageAccessibleByAdmin(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/system/update-manager');

        $this->assertResponseIsSuccessful();
    }

    // ---- Backup creation tests ----

    public function testRefreshRequiresCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('POST', '/en/system/update-manager/refresh', [
            '_token' => 'invalid',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testRefreshWithValidCsrfRedirectsToIndex(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $crawler = $client->request('GET', '/en/system/update-manager');
        $csrfToken = $this->getCsrfTokenFromPage($crawler, 'refresh');

        $client->request('POST', '/en/system/update-manager/refresh', [
            '_token' => $csrfToken,
        ]);

        // Must redirect (not return JSON), otherwise Turbo does not update the page
        $this->assertResponseRedirects('/en/system/update-manager');
    }

    public function testCreateBackupRequiresCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('POST', '/en/system/update-manager/backup', [
            '_token' => 'invalid',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateBackupWithValidCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // Load the page and extract CSRF token from the backup form
        $crawler = $client->request('GET', '/en/system/update-manager');
        $csrfToken = $this->getCsrfTokenFromPage($crawler, 'backup');

        $client->request('POST', '/en/system/update-manager/backup', [
            '_token' => $csrfToken,
        ]);

        $this->assertResponseRedirects();

        // Clean up: delete the backup that was just created
        $backupManager = $client->getContainer()->get(BackupManager::class);
        $backups = $backupManager->getBackups();
        foreach ($backups as $backup) {
            if (str_contains($backup['file'], 'manual')) {
                $backupManager->deleteBackup($backup['file']);
            }
        }
    }

    public function testCreateBackupBlockedWhenLocked(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // Load the page first to get CSRF token before locking
        $crawler = $client->request('GET', '/en/system/update-manager');
        $csrfToken = $this->getCsrfTokenFromPage($crawler, 'backup');

        // Acquire lock to simulate update in progress
        $updateExecutor = $client->getContainer()->get(UpdateExecutor::class);
        $updateExecutor->acquireLock();

        try {
            $client->request('POST', '/en/system/update-manager/backup', [
                '_token' => $csrfToken,
            ]);

            $this->assertResponseRedirects();
        } finally {
            // Always release lock
            $updateExecutor->releaseLock();
        }
    }

    // ---- Backup deletion tests ----

    public function testDeleteBackupRequiresCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('POST', '/en/system/update-manager/backup/delete', [
            '_token' => 'invalid',
            'filename' => 'test.zip',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteBackupWithValidCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // Create a temporary backup file so the page shows the delete form
        $backupManager = $client->getContainer()->get(BackupManager::class);
        $backupDir = $backupManager->getBackupDir();
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }
        $testFile = 'test-delete-' . uniqid() . '.zip';
        file_put_contents($backupDir . '/' . $testFile, 'test');

        // Load the page and extract CSRF token from the delete form
        $crawler = $client->request('GET', '/en/system/update-manager');
        $csrfToken = $this->getCsrfTokenFromPage($crawler, 'backup/delete');

        $client->request('POST', '/en/system/update-manager/backup/delete', [
            '_token' => $csrfToken,
            'filename' => $testFile,
        ]);

        $this->assertResponseRedirects();
        $this->assertFileDoesNotExist($backupDir . '/' . $testFile);
    }

    // ---- Log deletion tests ----

    public function testDeleteLogRequiresCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('POST', '/en/system/update-manager/log/delete', [
            '_token' => 'invalid',
            'filename' => 'test.log',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteLogWithValidCsrf(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // Create a temporary log file so the page shows the delete form
        $projectDir = $client->getContainer()->getParameter('kernel.project_dir');
        $logDir = $projectDir . '/var/log/updates';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        $testFile = 'update-test-delete-' . uniqid() . '.log';
        file_put_contents($logDir . '/' . $testFile, 'test log content');

        // Load the page and extract CSRF token from the log delete form
        $crawler = $client->request('GET', '/en/system/update-manager');
        $csrfToken = $this->getCsrfTokenFromPage($crawler, 'log/delete');

        $client->request('POST', '/en/system/update-manager/log/delete', [
            '_token' => $csrfToken,
            'filename' => $testFile,
        ]);

        $this->assertResponseRedirects();
        $this->assertFileDoesNotExist($logDir . '/' . $testFile);
    }

    // ---- Backup download tests ----

    public function testDownloadBackupBlockedByDefault(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // DISABLE_BACKUP_DOWNLOAD=1 is the default in .env, so this should return 403
        $client->request('POST', '/en/system/update-manager/backup/download', [
            '_token' => $this->createCsrfToken($client, 'update_manager_download'),
            'filename' => 'test.zip',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDownloadBackupRequiresPost(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // GET returns 404 since no GET route exists for this path
        $client->request('GET', '/en/system/update-manager/backup/download');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDownloadBackupRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('POST', '/en/system/update-manager/backup/download', [
            '_token' => $this->createCsrfToken($client, 'update_manager_download'),
            'filename' => 'test.zip',
        ]);

        // Should deny access (401 with HTTP Basic auth in test env)
        $this->assertResponseStatusCodeSame(401);
    }

    // ---- Backup details tests ----

    public function testBackupDetailsReturns404ForNonExistent(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/system/update-manager/backup/nonexistent.zip');

        $this->assertResponseStatusCodeSame(404);
    }

    // ---- Restore tests ----

    public function testRestoreBlockedWhenDisabled(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // DISABLE_BACKUP_RESTORE=1 is the default in .env, so this should return 403
        $client->request('POST', '/en/system/update-manager/restore', [
            '_token' => $this->createCsrfToken($client, 'update_manager_restore'),
            'filename' => 'test.zip',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testRestoreRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('POST', '/en/system/update-manager/restore', [
            '_token' => $this->createCsrfToken($client, 'update_manager_restore'),
            'filename' => 'test.zip',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    // ---- Start update tests ----

    public function testStartUpdateRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('POST', '/en/system/update-manager/start', [
            '_token' => $this->createCsrfToken($client, 'update_manager_start'),
            'version' => 'v1.0.0',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testStartUpdateBlockedWhenWebUpdatesDisabled(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        // DISABLE_WEB_UPDATES=1 is the default in .env
        $client->request('POST', '/en/system/update-manager/start', [
            '_token' => $this->createCsrfToken($client, 'update_manager_start'),
            'version' => 'v1.0.0',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    // ---- Status and progress tests ----

    public function testStatusEndpointRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('GET', '/en/system/update-manager/status');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testStatusEndpointAccessibleByAdmin(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/system/update-manager/status');

        $this->assertResponseIsSuccessful();
    }

    public function testProgressStatusEndpointRequiresAuth(): void
    {
        $client = static::createClient();

        $client->request('GET', '/en/system/update-manager/progress/status');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testProgressStatusEndpointAccessibleByAdmin(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/system/update-manager/progress/status');

        $this->assertResponseIsSuccessful();
    }

    // ---- Tests with the features enabled, which are disabled by default ----

    public function testOnlyKnownReleasesCanBeInstalled(): void
    {
        $checker = $this->createStub(UpdateChecker::class);
        $checker->method('getAvailableReleases')->willReturn([
            ['tag' => 'v99.0.0', 'draft' => false],
            ['tag' => 'v99.1.0', 'draft' => true],
        ]);
        $executor = $this->createMock(UpdateExecutor::class);
        $executor->method('validateUpdatePreconditions')->willReturn(['valid' => true, 'errors' => []]);
        $executor->expects(self::once())->method('startBackgroundUpdate')->with('v99.0.0')->willReturn(123);

        $this->withEnabledFeature('DISABLE_WEB_UPDATES', function () use ($checker, $executor): void {
            $client = static::createClient();
            $client->disableReboot();
            self::getContainer()->set(UpdateChecker::class, $checker);
            self::getContainer()->set(UpdateExecutor::class, $executor);
            $this->loginAsAdmin($client);
            $token = $this->createCsrfToken($client, 'update_manager_start');

            foreach (['dev_v3', '--check', 'v99.1.0', 'v99.0.0'] as $version) {
                $client->request('POST', '/en/system/update-manager/start', ['_token' => $token, 'version' => $version]);
                self::assertResponseRedirects('/en/system/update-manager'.($version === 'v99.0.0' ? '/progress' : ''));
            }
        });
    }

    public function testDownloadingAndRestoringBackupsRequiresVeryRecentLogin(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'partdb_backup');
        $backupManager = $this->createStub(BackupManager::class);
        $backupManager->method('getBackupDetails')->willReturn(['path' => $file, 'file' => 'backup.zip']);
        $backupManager->method('getBackups')->willReturn([['path' => $file, 'file' => 'backup.zip', 'date' => time(), 'size' => 100]]);

        try {
            $this->withEnabledFeature('DISABLE_BACKUP_DOWNLOAD', function () use ($backupManager): void {
                $client = static::createClient();
                $client->disableReboot();
                self::getContainer()->set(BackupManager::class, $backupManager);
                $admin = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'admin']);

                //This is recent, but not very recent
                $client->loginUser($admin, 'main', ['auth_proofs' => ['pwd' => time() - 1800]]);
                $crawler = $client->request('GET', '/en/system/update-manager');
                self::assertResponseIsSuccessful();
                $client->submit($crawler->filter('form[action$="/backup/download"]')->form());
                self::assertResponseRedirects('/en/login');
                $client->request('POST', '/en/system/update-manager/restore', [
                    '_token' => $this->createCsrfToken($client, 'update_manager_restore'),
                    'filename' => 'backup.zip',
                ], server: ['HTTP_REFERER' => 'http://localhost/en/system/update-manager']);
                self::assertResponseRedirects('/en/login');

                //The user returns to the update manager after the confirmation
                $crawler = $client->followRedirect();
                $client->submit($crawler->filter('form:has(input[name="_password"])')->form(['_password' => 'test']));
                self::assertResponseRedirects('http://localhost/en/system/update-manager');

                $client->loginUser($admin, 'main', ['auth_proofs' => ['pwd' => time() - 600]]);
                $crawler = $client->request('GET', '/en/system/update-manager');
                $client->submit($crawler->filter('form[action$="/backup/download"]')->form());
                self::assertResponseIsSuccessful();
                self::assertStringContainsString('backup.zip', (string) $client->getResponse()->headers->get('Content-Disposition'));
            });
        } finally {
            unlink($file);
        }
    }

    private function withEnabledFeature(string $disableEnv, callable $test): void
    {
        $old = [$_ENV[$disableEnv] ?? null, $_SERVER[$disableEnv] ?? null];
        $_ENV[$disableEnv] = $_SERVER[$disableEnv] = '0';
        try {
            $test();
        } finally {
            [$_ENV[$disableEnv], $_SERVER[$disableEnv]] = $old;
        }
    }

    public function testLogViewerShowsSizeInBytes(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $dir = static::getContainer()->getParameter('kernel.project_dir').'/var/log/updates';
        $created = !is_dir($dir) && mkdir($dir, 0777, true);
        $file = 'update-test-'.bin2hex(random_bytes(4)).'.log';
        file_put_contents($dir.'/'.$file, 'äöü €');

        try {
            $crawler = $client->request('GET', '/en/system/update-manager/log/'.$file);
            self::assertResponseIsSuccessful();
            self::assertSame('10 bytes', $crawler->filter('.card-header .badge')->text());
        } finally {
            unlink($dir.'/'.$file);
            if ($created) {
                rmdir($dir);
            }
        }
    }
}
