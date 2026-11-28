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

namespace App\Tests\Security\Voter;

use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parameters\AttachmentTypeParameter;
use App\Entity\Parameters\CategoryParameter;
use App\Entity\Parameters\CurrencyParameter;
use App\Entity\Parameters\FootprintParameter;
use App\Entity\Parameters\GroupParameter;
use App\Entity\Parameters\ManufacturerParameter;
use App\Entity\Parameters\MeasurementUnitParameter;
use App\Entity\Parameters\PartCustomStateParameter;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parameters\ProjectParameter;
use App\Entity\Parameters\StorageLocationParameter;
use App\Entity\Parameters\SupplierParameter;
use App\Security\Voter\ParameterVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(ParameterVoter::class)]
final class ParameterVoterTest extends AbstractVoterTestCase
{
    public static function parameterClassProvider(): \Iterator
    {
        yield [AttachmentTypeParameter::class, 'attachment_types'];
        yield [CategoryParameter::class, 'categories'];
        yield [CurrencyParameter::class, 'currencies'];
        yield [ProjectParameter::class, 'projects'];
        yield [FootprintParameter::class, 'footprints'];
        yield [GroupParameter::class, 'groups'];
        yield [ManufacturerParameter::class, 'manufacturers'];
        yield [MeasurementUnitParameter::class, 'measurement_units'];
        yield [PartParameter::class, 'parts'];
        yield [PartCustomStateParameter::class, 'part_custom_states'];
        yield [StorageLocationParameter::class, 'storelocations'];
        yield [SupplierParameter::class, 'suppliers'];
    }

    /**
     * @param  class-string<AbstractParameter>  $parameterClass
     */
    private function createParameterWithElement(string $parameterClass): AbstractParameter
    {
        $elementClass = $parameterClass::ALLOWED_ELEMENT_CLASS;
        $element = new $elementClass();
        $parameter = new $parameterClass();
        $element->addParameter($parameter);

        return $parameter;
    }

    #[DataProvider('parameterClassProvider')]
    public function testObjectDelegatesToOwningElement(string $parameterClass, string $permission): void
    {
        $parameter = $this->createParameterWithElement($parameterClass);

        $this->loginAs($this->createUser(100, [$permission => ['read']]));
        $this->assertGranted('read', $parameter);
        $this->assertDenied('edit', $parameter);
        $this->assertDenied('create', $parameter);
        $this->assertDenied('delete', $parameter);

        //create and delete of a parameter only need edit permission on the owning element
        $this->loginAs($this->createUser(100, [$permission => ['read', 'edit']]));
        $this->assertGranted('edit', $parameter);
        $this->assertGranted('create', $parameter);
        $this->assertGranted('delete', $parameter);
        $this->assertDenied('show_history', $parameter);
    }

    #[DataProvider('parameterClassProvider')]
    public function testObjectIsDeniedWithoutElementPermission(string $parameterClass, string $permission): void
    {
        $parameter = $this->createParameterWithElement($parameterClass);

        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->permissionManager->setAllOperationsOfPermission($user, $permission, false);
        $this->loginAs($user);

        $this->assertDenied('read', $parameter);
        $this->assertDenied('edit', $parameter);
    }

    #[DataProvider('parameterClassProvider')]
    public function testClassStringUsesElementPermission(string $parameterClass, string $permission): void
    {
        $this->loginAs($this->createUser(100, [$permission => ['read']]));
        $this->assertGranted('read', $parameterClass);
        $this->assertDenied('edit', $parameterClass);

        $this->loginAs($this->createUser(100, [$permission => ['read', 'edit']]));
        $this->assertGranted('edit', $parameterClass);
    }

    #[DataProvider('parameterClassProvider')]
    public function testParameterWithoutElementUsesClassPermission(string $parameterClass, string $permission): void
    {
        $this->loginAs($this->createUser(100, [$permission => ['read']]));
        $this->assertGranted('read', new $parameterClass());
        $this->assertDenied('edit', new $parameterClass());
    }

    public function testBaseClassStringFallsBackToPartPermission(): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        $this->assertGranted('read', AbstractParameter::class);
        $this->assertDenied('edit', AbstractParameter::class);

        $this->loginAs($this->createUser(100, ['categories' => true]));
        $this->assertDenied('read', AbstractParameter::class);
    }

    public function testHistoryOperationsDelegateToElement(): void
    {
        $parameter = $this->createParameterWithElement(PartParameter::class);

        $this->loginAs($this->createUser(100, ['parts' => ['show_history']]));
        $this->assertGranted('show_history', $parameter);
        $this->assertDenied('revert_element', $parameter);

        $this->loginAs($this->createUser(100, ['parts' => ['revert_element']]));
        $this->assertGranted('revert_element', $parameter);
    }
}
