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

namespace App\Tests\Settings\BehaviorSettings;

use App\Settings\BehaviorSettings\BomTableColumns;
use App\Settings\BehaviorSettings\TableSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;

final class TableSettingsTest extends TestCase
{
    public function testTheHashChangesWithTheDefaultColumns(): void
    {
        /** @var TableSettings $settings */
        $settings = SettingsTestHelper::createSettingsDummy(TableSettings::class);
        $bomKey = $settings->getDefaultColumnsHash('bom');
        $partsKey = $settings->getDefaultColumnsHash('parts');

        //The hash is stable as long as the columns do not change
        $this->assertSame($bomKey, $settings->getDefaultColumnsHash('bom'));

        $settings->bomDefaultColumns = [...$settings->bomDefaultColumns, BomTableColumns::IPN];
        $this->assertNotSame($bomKey, $settings->getDefaultColumnsHash('bom'));
        //The other table is not affected
        $this->assertSame($partsKey, $settings->getDefaultColumnsHash('parts'));

        //Only reordering the columns changes the hash too, as the saved state refers to the columns by their position
        $settings->partsDefaultColumns = array_reverse($settings->partsDefaultColumns);
        $this->assertNotSame($partsKey, $settings->getDefaultColumnsHash('parts'));
    }

    public function testUnknownTableIsRejected(): void
    {
        /** @var TableSettings $settings */
        $settings = SettingsTestHelper::createSettingsDummy(TableSettings::class);
        $this->expectException(\InvalidArgumentException::class);
        $settings->getDefaultColumnsHash('unknown');
    }

    public function testBomDefaultColumnsCanBeSetViaEnv(): void
    {
        $this->assertSame([BomTableColumns::NAME, BomTableColumns::IPN, BomTableColumns::QUANTITY],
            TableSettings::mapBomDefaultColumnsEnv('name, ipn,quantity'));

        $this->expectException(\InvalidArgumentException::class);
        TableSettings::mapBomDefaultColumnsEnv('name,unknown');
    }
}
