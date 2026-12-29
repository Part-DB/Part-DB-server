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

namespace App\Tests\Command;

use App\Command\OAuthGenerateKeysCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class OAuthGenerateKeysCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/partdb_oauth_keys_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testKeysAreOnlyReadableByTheOwner(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand($this->dir.'/private.key'));

        self::assertStringContainsString('PRIVATE KEY', (string) file_get_contents($this->dir.'/private.key'));
        self::assertStringContainsString('PUBLIC KEY', (string) file_get_contents($this->dir.'/public.key'));
        self::assertSame(0600, fileperms($this->dir.'/private.key') & 0777);
    }

    public function testFailsIfTheKeysCanNotBeWritten(): void
    {
        //A folder can not be overwritten with a file (missing write permissions have no effect for root)
        (new Filesystem())->dumpFile($this->dir.'/private.key/file', 'test');

        self::assertSame(Command::FAILURE, $this->runCommand($this->dir.'/private.key'));
    }

    private function runCommand(string $privateKey): int
    {
        return (new CommandTester(new OAuthGenerateKeysCommand($privateKey, $this->dir.'/public.key', 'test')))->execute([]);
    }
}
