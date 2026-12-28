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

namespace App\Tests\Form\Type;

use App\Entity\Parts\MeasurementUnit;
use App\Form\Type\SIUnitType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;

final class SIUnitTypeTest extends KernelTestCase
{
    public static function valueProvider(): \Iterator
    {
        yield 'kilo' => [1500.0, 1.5, 3];
        yield 'no prefix' => [15.0, 15.0, 0];
        yield 'zero' => [0.0, 0.0, 0];
        //There are no choices for giga and nano
        yield 'larger than the largest prefix' => [5e9, 5000.0, 6];
        yield 'smaller than the smallest prefix' => [5e-9, 0.005, -6];
    }

    #[DataProvider('valueProvider')]
    public function testValueIsKept(float $value, float $shown, int $prefix): void
    {
        $unit = (new MeasurementUnit())->setUnit('m')->setUseSIPrefix(true);
        $factory = self::getContainer()->get(FormFactoryInterface::class);
        $form = $factory->create(SIUnitType::class, $value, ['measurement_unit' => $unit, 'csrf_protection' => false]);

        $this->assertEqualsWithDelta($shown, $form->get('value')->getData(), 1e-9);
        $this->assertSame($prefix, $form->get('prefix')->getData());

        //Submitting the shown values must not change anything
        $view = $form->createView();
        $form->submit(['value' => $view['value']->vars['value'], 'prefix' => $view['prefix']->vars['value']]);
        $this->assertEqualsWithDelta($value, $form->getData(), $value * 1e-9);
    }

    public function testStep(): void
    {
        $factory = self::getContainer()->get(FormFactoryInterface::class);
        //1.5k is a valid integer, but would be rejected by the browser with a step of 1
        foreach ([[true, 'any'], [false, '1']] as [$use_prefix, $step]) {
            $unit = (new MeasurementUnit())->setUnit('pcs')->setIsInteger(true)->setUseSIPrefix($use_prefix);
            $view = $factory->create(SIUnitType::class, 1500.0, ['measurement_unit' => $unit])->createView();
            $this->assertSame($step, $view['value']->vars['attr']['step']);
        }
    }
}
