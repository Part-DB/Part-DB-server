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

namespace App\Tests\Services\Attachments;

use App\Repository\AttachmentRepository;
use App\Services\Attachments\AttachmentPathResolver;
use App\Services\Attachments\AttachmentReverseSearch;
use App\Services\Attachments\AttachmentURLGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttachmentReverseSearchTest extends TestCase
{
    public static function assetPathProvider(): \Iterator
    {
        yield 'public file' => ['media/part/1/test.png'];
        //CacheManager::remove(null) would remove the thumbnails of all files
        yield 'private file' => [null];
    }

    #[DataProvider('assetPathProvider')]
    public function testOnlyThumbnailsOfDeletedFileAreRemoved(?string $assetPath): void
    {
        $repository = $this->createStub(AttachmentRepository::class);
        $repository->method('findBy')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $urlGenerator = $this->createStub(AttachmentURLGenerator::class);
        $urlGenerator->method('absolutePathToAssetPath')->willReturn($assetPath);

        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects($assetPath === null ? $this->never() : $this->once())->method('remove')->with($assetPath);

        $path = tempnam(sys_get_temp_dir(), 'partdb');
        $service = new AttachmentReverseSearch($em, $this->createStub(AttachmentPathResolver::class), $cacheManager, $urlGenerator);

        $this->assertTrue($service->deleteIfNotUsed(new \SplFileInfo($path)));
        $this->assertFileDoesNotExist($path);
    }
}
