<?php

declare(strict_types=1);

/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace App\Tests\Command\Logs;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ShowEventLogCommandTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $input
     */
    private function showLogs(array $input): CommandTester
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('partdb:logs:show'));
        $tester->execute($input);

        return $tester;
    }

    public function testShowOnePage(): void
    {
        self::assertSame(Command::SUCCESS, $this->showLogs(['--count' => '5', '--onePage' => true])->getStatusCode());
    }

    #[DataProvider('invalidCountProvider')]
    public function testInvalidCountIsRejected(string $count): void
    {
        $tester = $this->showLogs(['--count' => $count, '--onePage' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('--count', $tester->getDisplay());
    }

    public static function invalidCountProvider(): \Iterator
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'not a number' => ['abc'];
    }
}
