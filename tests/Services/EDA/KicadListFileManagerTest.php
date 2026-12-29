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

namespace App\Tests\Services\EDA;

use App\Services\EDA\KicadListFileManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class KicadListFileManagerTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/partdb_kicad_'.bin2hex(random_bytes(6));
        mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testMissingFilesAreCreated(): void
    {
        mkdir($this->projectDir.'/public/kicad', recursive: true);
        $manager = new KicadListFileManager($this->projectDir);

        $this->assertSame([], $manager->warmUp(''));
        $this->assertFileExists($this->projectDir.'/public/kicad/footprints_custom.txt');
        $this->assertStringStartsWith('#', $manager->getCustomSymbolsContent());
    }

    /**
     * The folder does not exist here, as the permissions of a folder have no effect if the tests are run as root
     */
    public function testNotWritableFolderIsOnlyAnErrorOnSaving(): void
    {
        $manager = new KicadListFileManager($this->projectDir);

        $this->assertSame([], $manager->warmUp(''));
        $this->assertSame('', $manager->getCustomFootprintsContent());
        $this->assertSame('', $manager->getCustomSymbolsContent());

        $this->expectException(\RuntimeException::class);
        $manager->saveCustom('A:B', 'C:D');
    }
}
