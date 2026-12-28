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

namespace App\Tests\Form\Filters\Constraints;

use App\DataTables\Filters\Constraints\NumberConstraint;
use App\Form\Filters\Constraints\NumberConstraintType;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Form\Test\TypeTestCase;

#[AllowMockObjectsWithoutExpectations]
final class NumberConstraintTypeTest extends TypeTestCase
{
    #[TestWith([0.0005])]
    #[TestWith([1.23456])]
    #[TestWith([1234567.5])]
    #[TestWith([-3.0])]
    public function testValuesAreNotRounded(float $value): void
    {
        $constraint = new NumberConstraint('part.id');
        $constraint->setValue1($value);
        $constraint->setValue2($value);
        $view = $this->factory->create(NumberConstraintType::class, $constraint)->createView();

        $this->assertSame($value, (float) $view['value1']->vars['value']);
        $this->assertSame($value, (float) $view['value2']->vars['value']);

        //The shown values must result in the same filter, when the form is submitted again
        $submitted = new NumberConstraint('part.id');
        $form = $this->factory->create(NumberConstraintType::class, $submitted);
        $form->submit(['operator' => '=', 'value1' => $view['value1']->vars['value'], 'value2' => '']);
        $this->assertTrue($form->isSynchronized());
        $this->assertEquals($value, $submitted->getValue1());
        $this->assertNull($submitted->getValue2());
    }
}
