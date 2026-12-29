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

namespace App\Tests\Command\Attachments;

use App\Command\Attachments\CleanAttachmentsCommand;
use App\Services\Attachments\AttachmentManager;
use App\Services\Attachments\AttachmentPathResolver;
use App\Services\Attachments\AttachmentReverseSearch;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class CleanAttachmentsCommandTest extends TestCase
{
    private string $dir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->dir = sys_get_temp_dir().'/partdb_clean_'.bin2hex(random_bytes(6));
        $this->fs->mkdir([$this->dir.'/media', $this->dir.'/secure']);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->dir);
    }

    public function testEmptyFoldersAreRemovedButNotTheMediaFolders(): void
    {
        $this->fs->dumpFile($this->dir.'/media/part/1/abandoned.txt', 'test');
        $this->fs->dumpFile($this->dir.'/media/part/2/.hidden', 'test');
        $this->fs->dumpFile($this->dir.'/secure/part/1/abandoned.txt', 'test');

        $this->clean();

        $this->assertDirectoryDoesNotExist($this->dir.'/media/part/1');
        $this->assertFileExists($this->dir.'/media/part/2/.hidden');
        $this->assertDirectoryExists($this->dir.'/secure');
        $this->assertDirectoryDoesNotExist($this->dir.'/secure/part');
    }

    public function testDatabaseAndKeysAreNeverRemoved(): void
    {
        $kept = ['secure/app.db', 'secure/app.db-journal', 'secure/oauth_private.key', 'secure/oauth_public.key'];
        foreach ([...$kept, 'secure/part/1/abandoned.txt', 'media/abandoned.txt'] as $file) {
            $this->fs->dumpFile($this->dir.'/'.$file, 'test');
        }

        $this->clean($this->dir.'/secure/app.db');

        foreach ($kept as $file) {
            $this->assertFileExists($this->dir.'/'.$file);
        }
        $this->assertFileDoesNotExist($this->dir.'/secure/part/1/abandoned.txt');
        $this->assertFileDoesNotExist($this->dir.'/media/abandoned.txt');
    }

    public function testDatabaseInSubfolderIsNotRemoved(): void
    {
        $this->fs->dumpFile($this->dir.'/secure/db/app.db', 'test');
        $this->fs->dumpFile($this->dir.'/secure/db/app.db-wal', 'test');
        $this->fs->dumpFile($this->dir.'/secure/db/other.txt', 'test');

        $this->clean($this->dir.'/secure/../secure/db/app.db');

        $this->assertFileExists($this->dir.'/secure/db/app.db');
        $this->assertFileExists($this->dir.'/secure/db/app.db-wal');
        $this->assertFileDoesNotExist($this->dir.'/secure/db/other.txt');
    }

    private function clean(?string $database = null): void
    {
        $pathResolver = $this->createStub(AttachmentPathResolver::class);
        $pathResolver->method('getMediaPath')->willReturn($this->dir.'/media');
        $pathResolver->method('getSecurePath')->willReturn($this->dir.'/secure');
        $reverseSearch = $this->createStub(AttachmentReverseSearch::class);
        $reverseSearch->method('findAttachmentsByFile')->willReturn([]);

        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')->willReturn(['path' => $database]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $tester = new CommandTester(new CleanAttachmentsCommand($this->createStub(AttachmentManager::class), $reverseSearch, $pathResolver, $entityManager));
        $tester->setInputs(['yes']);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }
}
