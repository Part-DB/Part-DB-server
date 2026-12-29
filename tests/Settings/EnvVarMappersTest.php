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

namespace App\Tests\Settings;

use App\Services\LogSystem\EventCommentType;
use App\Settings\BehaviorSettings\PartTableColumns;
use App\Settings\BehaviorSettings\TableSettings;
use App\Settings\SystemSettings\HistorySettings;
use App\Settings\SystemSettings\LocalizationSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tests how the values of env variables are converted to the values of the settings.
 */
final class EnvVarMappersTest extends KernelTestCase
{
    public static function partsDefaultColumnsProvider(): \Generator
    {
        $expected = [PartTableColumns::NAME, PartTableColumns::ID];

        yield 'simple' => ['name,id', $expected];
        yield 'spaces' => [' name, id ', $expected];
        yield 'trailing comma' => ['name,id,', $expected];
        yield 'duplicates' => ['name,id,name', $expected];
    }

    #[DataProvider('partsDefaultColumnsProvider')]
    public function testPartsDefaultColumns(string $value, array $expected): void
    {
        $this->assertSame($expected, TableSettings::mapPartsDefaultColumnsEnv($value));
    }

    public function testPartsDefaultColumnsSkipsUnknownColumns(): void
    {
        $this->expectErrorLog();

        $this->assertSame([PartTableColumns::NAME], TableSettings::mapPartsDefaultColumnsEnv('name,unknown'));
    }

    public function testPartsDefaultColumnsUsesDefaultIfEmpty(): void
    {
        self::bootKernel();
        $default = self::getContainer()->get(SettingsManagerInterface::class)->get(TableSettings::class)->partsDefaultColumns;

        $this->assertNotEmpty($default);
        $this->assertSame($default, TableSettings::mapPartsDefaultColumnsEnv(''));
        $this->assertSame($default, TableSettings::mapPartsDefaultColumnsEnv(' , '));
    }

    public function testEnforceComments(): void
    {
        $expected = [EventCommentType::PART_EDIT, EventCommentType::PART_DELETE];

        $this->assertSame([], HistorySettings::mapEnforceComments(''));
        $this->assertSame($expected, HistorySettings::mapEnforceComments('part_edit,part_delete'));
        $this->assertSame($expected, HistorySettings::mapEnforceComments('part_edit, part_delete,'));
        $this->assertSame($expected, HistorySettings::mapEnforceComments('part_edit,part_delete,part_edit'));
    }

    public function testEnforceCommentsRejectsUnknownTypes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ENFORCE_CHANGE_COMMENTS_FOR');

        HistorySettings::mapEnforceComments('part_edit,unknown');
    }

    public function testBaseCurrency(): void
    {
        $this->assertSame('USD', LocalizationSettings::mapBaseCurrencyEnv('USD'));
        $this->assertSame('USD', LocalizationSettings::mapBaseCurrencyEnv(' usd '));
        $this->assertSame('EUR', LocalizationSettings::mapBaseCurrencyEnv(''));
    }

    public function testBaseCurrencyMapperIsUsed(): void
    {
        $old = $_ENV['BASE_CURRENCY'] ?? null;
        $oldServer = $_SERVER['BASE_CURRENCY'] ?? null;
        $_ENV['BASE_CURRENCY'] = $_SERVER['BASE_CURRENCY'] = 'usd';

        try {
            self::bootKernel();
            $settings = self::getContainer()->get(SettingsManagerInterface::class)->get(LocalizationSettings::class);
            $this->assertSame('USD', $settings->baseCurrency);
        } finally {
            unset($_ENV['BASE_CURRENCY'], $_SERVER['BASE_CURRENCY']);
            if ($old !== null) {
                $_ENV['BASE_CURRENCY'] = $old;
            }
            if ($oldServer !== null) {
                $_SERVER['BASE_CURRENCY'] = $oldServer;
            }
        }
    }
}
