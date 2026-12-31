<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Twig;

use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\PartCustomState;
use App\Entity\ProjectSystem\Project;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\Parts\Tag;
use App\Entity\PriceInformations\Currency;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Twig\EntityExtension;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EntityExtensionTest extends WebTestCase
{
    /** @var EntityExtension */
    protected $service;

    protected function setUp(): void
    {
        //Get a service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(EntityExtension::class);
    }

    public function testGetEntityType(): void
    {
        $this->assertSame('part', $this->service->entityType(new Part()));
        $this->assertSame('footprint', $this->service->entityType(new Footprint()));
        $this->assertSame('storage_location', $this->service->entityType(new StorageLocation()));
        $this->assertSame('manufacturer', $this->service->entityType(new Manufacturer()));
        $this->assertSame('category', $this->service->entityType(new Category()));
        $this->assertSame('project', $this->service->entityType(new Project()));
        $this->assertSame('attachment', $this->service->entityType(new PartAttachment()));
        $this->assertSame('supplier', $this->service->entityType(new Supplier()));
        $this->assertSame('user', $this->service->entityType(new User()));
        $this->assertSame('group', $this->service->entityType(new Group()));
        $this->assertSame('currency', $this->service->entityType(new Currency()));
        $this->assertSame('measurement_unit', $this->service->entityType(new MeasurementUnit()));
        $this->assertSame('label_profile', $this->service->entityType(new LabelProfile()));
        $this->assertSame('part_custom_state', $this->service->entityType(new PartCustomState()));
        $this->assertSame('tag', $this->service->entityType(new Tag()));
        $this->assertSame('part_lot', $this->service->entityType(new PartLot()));
        $this->assertNull($this->service->entityType(new \stdClass()));
    }

}
