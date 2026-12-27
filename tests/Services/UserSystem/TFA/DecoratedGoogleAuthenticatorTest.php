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
namespace App\Tests\Services\UserSystem\TFA;

use App\Entity\UserSystem\User;
use App\Settings\SystemSettings\CustomizationSettings;
use OTPHP\Factory;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Google\GoogleAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DecoratedGoogleAuthenticatorTest extends KernelTestCase
{
    private GoogleAuthenticatorInterface $service;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(GoogleAuthenticatorInterface::class);

        $this->user = new User();
        $this->user->setName('test');
        $this->user->setGoogleAuthenticatorSecret($this->service->generateSecret());
    }

    public static function instanceNameProvider(): \Iterator
    {
        yield 'default' => ['Part-DB', 'Part-DB'];
        yield 'special characters' => ['Müller & Söhne 100%', 'Müller & Söhne 100%'];
        yield 'colon' => ['Lab: Workshop', 'Lab Workshop'];
        yield 'colon without spaces' => ['Lab:Workshop', 'Lab Workshop'];
        yield 'only colon' => [':', 'Part-DB'];
        yield 'empty' => ['', 'Part-DB'];
    }

    #[DataProvider('instanceNameProvider')]
    public function testGetQRContent(string $instanceName, string $expectedIssuer): void
    {
        self::getContainer()->get(CustomizationSettings::class)->instanceName = $instanceName;

        $otp = Factory::loadFromProvisioningUri($this->service->getQRContent($this->user));

        $this->assertSame($expectedIssuer, $otp->getIssuer());
        $this->assertSame('test@Part-DB', $otp->getLabel());
        $this->assertSame($this->user->getGoogleAuthenticatorSecret(), $otp->getSecret());
    }

    public function testCheckCodeWithColonInInstanceName(): void
    {
        self::getContainer()->get(CustomizationSettings::class)->instanceName = 'Lab: Workshop';

        $code = TOTP::createFromSecret($this->user->getGoogleAuthenticatorSecret())->now();

        $this->assertTrue($this->service->checkCode($this->user, $code));
    }
}
