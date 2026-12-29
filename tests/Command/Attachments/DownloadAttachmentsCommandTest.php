<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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

use App\Command\Attachments\DownloadAttachmentsCommand;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Settings\SystemSettings\AttachmentsSettings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DownloadAttachmentsCommandTest extends TestCase
{
    public function testDisabledDownloadsAreReported(): void
    {
        $settings = (new \ReflectionClass(AttachmentsSettings::class))->newInstanceWithoutConstructor();
        $settings->allowDownloads = false;
        $handler = $this->createMock(AttachmentSubmitHandler::class);
        $handler->expects($this->never())->method('handleUpload');

        $tester = new CommandTester(new DownloadAttachmentsCommand($handler, self::createStub(EntityManagerInterface::class), $settings));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('disabled in the settings', $tester->getDisplay());
    }
}
