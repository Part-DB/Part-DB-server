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
namespace App\Tests\Serializer;

use App\Serializer\BigNumberNormalizer;
use Brick\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

final class BigNumberNormalizerTest extends WebTestCase
{
    /** @var BigNumberNormalizer */
    protected $service;

    protected function setUp(): void
    {
        //Get an service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(BigNumberNormalizer::class);
    }

    public function testNormalize(): void
    {
        $bigDecimal = BigDecimal::of('1.23456789');
        $this->assertSame('1.23456789', $this->service->normalize($bigDecimal));
    }

    public function testSupportsNormalization(): void
    {
        //Normalizer must only support BigNumber objects (and child classes)
        $this->assertFalse($this->service->supportsNormalization(new \stdClass()));

        $bigNumber = BigNumber::of(1);
        $this->assertTrue($this->service->supportsNormalization($bigNumber));

        $bigDecimal = BigDecimal::of(1);
        $this->assertTrue($this->service->supportsNormalization($bigDecimal));
    }

    public function testSupportsDenormalization(): void
    {
        //Denormalizer must only support BigNumber objects (and child classes)
        $this->assertFalse($this->service->supportsDenormalization("1.23", \stdClass::class));

        //Invalid data must not be passed to other denormalizers, as they would create broken numbers
        $this->assertTrue($this->service->supportsDenormalization(['value' => 1], BigDecimal::class));
        $this->assertFalse($this->service->supportsDenormalization(null, BigDecimal::class));

        //Using the right class and data type
        $this->assertTrue($this->service->supportsDenormalization("1.23", BigDecimal::class));
        $this->assertTrue($this->service->supportsDenormalization("123", BigInteger::class));
        $this->assertTrue($this->service->supportsDenormalization(123, BigInteger::class));
        $this->assertTrue($this->service->supportsDenormalization(12.3, BigDecimal::class));
    }

    public function testDenormalize(): void
    {
        $bigDecimal = $this->service->denormalize("1.23456789", BigDecimal::class);
        $this->assertInstanceOf(BigDecimal::class, $bigDecimal);
        $this->assertSame('1.23456789', (string) $bigDecimal);

        $bigInteger = $this->service->denormalize(1234, BigInteger::class);
        $this->assertInstanceOf(BigInteger::class, $bigInteger);
        $this->assertSame('1234', (string) $bigInteger);

        $this->assertSame('0.1', (string) $this->service->denormalize(0.1, BigDecimal::class));

        $this->assertNull($this->service->denormalize('', BigDecimal::class));
    }

    public static function invalidDataProvider(): \Iterator
    {
        yield 'text' => ['abc', BigDecimal::class];
        yield 'array' => [['value' => 1], BigDecimal::class];
        yield 'boolean' => [true, BigDecimal::class];
        yield 'fraction as integer' => [1.5, BigInteger::class];
    }

    #[DataProvider('invalidDataProvider')]
    public function testDenormalizeInvalidData(mixed $data, string $type): void
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->service->denormalize($data, $type);
    }
}
