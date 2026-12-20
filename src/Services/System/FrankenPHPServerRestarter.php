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


namespace App\Services\System;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Allows to restart the application server, so the Symfony kernel is initialized again (e.g. to apply changed
 * settings that are evaluated while the kernel is booted, like the enabled features of the menu).
 *
 * This is needed when running in FrankenPHP worker mode, where the kernel is kept in memory between requests.
 * FrankenPHP watches the trigger file (see worker.Caddyfile) and restarts its workers when it is modified.
 * The restart is deferred to the end of the request, so the current response is not affected.
 *
 * If the application is not running under FrankenPHP (e.g. PHP-FPM, Apache or CLI), all methods are a no-op.
 */
final class FrankenPHPServerRestarter
{
    /**
     * The path of the trigger file relative to the project dir. Must match the watch directive in worker.Caddyfile.
     * It is in its own directory, as FrankenPHP watches the whole directory of the file recursively.
     */
    public const TRIGGER_FILE = 'var/frankenphp/frankenphp_restart.trigger';

    private bool $restartRequested = false;

    private readonly string $triggerFile;

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')] string $projectDir,
        private readonly LoggerInterface $logger,
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?bool $frankenPHPOverride = null,
    ) {
        $this->triggerFile = $projectDir . '/' . self::TRIGGER_FILE;
    }

    /**
     * Whether the application is currently served by FrankenPHP (classic or worker mode).
     */
    public function isFrankenPHP(): bool
    {
        return $this->frankenPHPOverride ?? function_exists('frankenphp_handle_request');
    }

    /**
     * Returns the absolute path of the file, which is written to trigger a restart.
     */
    public function getTriggerFile(): string
    {
        return $this->triggerFile;
    }

    /**
     * Request a restart of the server. It is executed after the current response was sent (or immediately, if there
     * is no request, e.g. in CLI), so calling this multiple times only causes one restart.
     */
    public function requestRestart(): void
    {
        if (!$this->isFrankenPHP()) {
            return;
        }

        $this->restartRequested = true;
    }

    /**
     * Whether a restart was requested, but not yet executed.
     */
    public function isRestartRequested(): bool
    {
        return $this->restartRequested;
    }

    /**
     * Writes the trigger file immediately. Returns true on success, false on failure or if not running under FrankenPHP.
     */
    public function restartNow(): bool
    {
        $this->restartRequested = false;

        if (!$this->isFrankenPHP()) {
            return false;
        }

        try {
            $this->filesystem->mkdir(dirname($this->triggerFile));
            //The watcher of FrankenPHP does not see changes of only the timestamp (like touch() does), so the content
            //of the file has to be changed
            if (false === @file_put_contents($this->triggerFile, (string) microtime(true))) {
                throw new IOException('Could not write to file ' . $this->triggerFile, 0, null, $this->triggerFile);
            }
            $this->logger->info('Server restart triggered by writing ' . $this->triggerFile);

            return true;
        } catch (IOException $exception) {
            $this->logger->warning('Could not write the server restart trigger file: ' . $exception->getMessage());

            return false;
        }
    }

    #[AsEventListener]
    public function onTerminate(TerminateEvent $event): void
    {
        if ($this->restartRequested) {
            $this->restartNow();
        }
    }
}
