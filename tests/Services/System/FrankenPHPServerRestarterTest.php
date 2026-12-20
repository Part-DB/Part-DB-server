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

namespace App\Tests\Services\System;

use App\Services\System\FrankenPHPServerRestarter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpFoundation\Response;

final class FrankenPHPServerRestarterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/partdb_restarter_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function terminateEvent(): TerminateEvent
    {
        return new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());
    }

    public function testRestartNowWritesTriggerFile(): void
    {
        $restarter = new FrankenPHPServerRestarter($this->dir, new NullLogger(), frankenPHPOverride: true);
        $this->assertFileDoesNotExist($restarter->getTriggerFile());

        $this->assertTrue($restarter->restartNow());
        $this->assertFileExists($restarter->getTriggerFile());

        //The content must change on subsequent restarts, as the file watcher does not see timestamp-only changes
        $first = file_get_contents($restarter->getTriggerFile());
        usleep(1000);
        $this->assertTrue($restarter->restartNow());
        $this->assertNotSame($first, file_get_contents($restarter->getTriggerFile()));
    }

    public function testRestartIsDeferredUntilTerminate(): void
    {
        $restarter = new FrankenPHPServerRestarter($this->dir, new NullLogger(), frankenPHPOverride: true);

        $restarter->onTerminate($this->terminateEvent());
        $this->assertFileDoesNotExist($restarter->getTriggerFile());

        $restarter->requestRestart();
        $restarter->requestRestart();
        $this->assertTrue($restarter->isRestartRequested());
        $this->assertFileDoesNotExist($restarter->getTriggerFile());

        $restarter->onTerminate($this->terminateEvent());
        $this->assertFileExists($restarter->getTriggerFile());
        $this->assertFalse($restarter->isRestartRequested());
    }

    public function testNoopIfNotRunningUnderFrankenPHP(): void
    {
        $restarter = new FrankenPHPServerRestarter($this->dir, new NullLogger(), frankenPHPOverride: false);

        $restarter->requestRestart();
        $this->assertFalse($restarter->isRestartRequested());
        $this->assertFalse($restarter->restartNow());

        $restarter->onTerminate($this->terminateEvent());
        $this->assertFileDoesNotExist($restarter->getTriggerFile());
    }

    public function testAutoDetectionIsNoopInCli(): void
    {
        //The test runs in the CLI SAPI, where FrankenPHP functions are not available
        $restarter = new FrankenPHPServerRestarter($this->dir, new NullLogger());

        $this->assertSame(function_exists('frankenphp_handle_request'), $restarter->isFrankenPHP());
    }
}
