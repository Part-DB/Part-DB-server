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

use App\Settings\InfoProviderSystem\InfoProviderGeneralSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;

final class InfoProviderGeneralSettingsTest extends TestCase
{
    public function testNoDistributorIsIgnoredByDefault(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(InfoProviderGeneralSettings::class);

        $this->assertFalse($settings->isIgnoredDistributor('Rochester Electronics'));
        $this->assertFalse($settings->isIgnoredDistributor(null));
    }

    public function testIgnoredDistributorsAreComparedWithoutCaseAndWhitespace(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(InfoProviderGeneralSettings::class);
        $settings->ignoredDistributors = [' Rochester Electronics ', ''];

        $this->assertTrue($settings->isIgnoredDistributor('Rochester Electronics'));
        $this->assertTrue($settings->isIgnoredDistributor('ROCHESTER   electronics'));
        $this->assertFalse($settings->isIgnoredDistributor('Rochester'));
        $this->assertFalse($settings->isIgnoredDistributor('DigiKey'));
        //An empty entry must not match distributors without a name
        $this->assertFalse($settings->isIgnoredDistributor(''));
        $this->assertFalse($settings->isIgnoredDistributor(null));
    }
}
