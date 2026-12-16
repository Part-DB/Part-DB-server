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

namespace App\Tests\Settings;

use App\Settings\ExternalPartLinkSettings;
use App\Tests\SettingsTestHelper;
use Jbtronics\SettingsBundle\Manager\SettingsValidatorInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExternalPartLinkSettingsTest extends KernelTestCase
{
    private function validate(?string $additionalUrlSchemes): array
    {
        /** @var ExternalPartLinkSettings $settings */
        $settings = SettingsTestHelper::createSettingsDummy(ExternalPartLinkSettings::class);
        $settings->additionalUrlSchemes = $additionalUrlSchemes;

        return self::getContainer()->get(SettingsValidatorInterface::class)->validate($settings);
    }

    public function testValidAdditionalUrlSchemesAreAccepted(): void
    {
        $this->assertSame([], $this->validate(null));
        $this->assertSame([], $this->validate('myerp, myapp'));
    }

    public function testInvalidAndForbiddenAdditionalUrlSchemesAreRejected(): void
    {
        $errors = $this->validate('myerp, javascript, a b');

        $this->assertArrayHasKey('additionalUrlSchemes', $errors);
        $this->assertStringContainsString('javascript, a b', $errors['additionalUrlSchemes'][0]);
    }
}
