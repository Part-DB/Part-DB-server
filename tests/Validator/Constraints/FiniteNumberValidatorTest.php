<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

declare(strict_types=1);
namespace App\Validator\Constraints;
namespace App\Tests\Validator\Constraints;

use App\Validator\Constraints\FiniteNumber;
use App\Validator\Constraints\FiniteNumberValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<FiniteNumberValidator>
 */
final class FiniteNumberValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): FiniteNumberValidator
    {
        return new FiniteNumberValidator();
    }

    #[DataProvider('validProvider')]
    public function testValid(mixed $value): void
    {
        $this->validator->validate($value, new FiniteNumber());
        $this->assertNoViolation();
    }

    public static function validProvider(): \Iterator
    {
        yield [null];
        yield [0.0];
        yield [-1.5];
        yield [PHP_FLOAT_MAX];
        yield [5];
        yield ['text'];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(float $value): void
    {
        $this->validator->validate($value, new FiniteNumber());
        $this->buildViolation('validator.number_must_be_finite')->assertRaised();
    }

    public static function invalidProvider(): \Iterator
    {
        yield [INF];
        yield [-INF];
        yield [NAN];
    }
}
