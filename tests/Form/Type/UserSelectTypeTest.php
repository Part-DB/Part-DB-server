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

use App\Form\Type\UserSelectType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UserSelectTypeTest extends KernelTestCase
{
    public function testUsersCanNotBeCreated(): void
    {
        self::bootKernel();
        $form = self::getContainer()->get('form.factory')->create(UserSelectType::class, null, ['csrf_protection' => false]);
        $form->submit('$%$New user');

        $this->assertFalse($form->isValid());
        $this->assertNull($form->getData());
    }
}
