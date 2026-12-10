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

namespace App\Tests\Services\EntitySystem;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\LabelAttachment;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Attachments\StorageLocationAttachment;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parameters\ProjectParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\ProjectSystem\Project;
use App\Services\ElementTypes;
use App\Services\EntitySystem\EntityConfigRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EntityConfigRegistryTest extends KernelTestCase
{
    private EntityConfigRegistry $registry;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->registry = self::getContainer()->get(EntityConfigRegistry::class);
    }

    public function testEveryAttachmentAndParameterClassBelongsToAnEntityConfig(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        foreach ($em->getClassMetadata(Attachment::class)->discriminatorMap as $class) {
            $this->assertNotNull($this->registry->findConfigByAttachmentClass($class), $class);
        }
        foreach ($em->getClassMetadata(AbstractParameter::class)->discriminatorMap as $class) {
            $this->assertNotNull($this->registry->findConfigByParameterClass($class), $class);
        }
    }

    public function testFindConfigByAttachmentClass(): void
    {
        $this->assertSame(Part::class, $this->registry->findConfigByAttachmentClass(PartAttachment::class)?->getEntityClass());
        $this->assertNull($this->registry->findConfigByAttachmentClass(Attachment::class));
    }

    public function testFindConfigByParameterClass(): void
    {
        $this->assertSame(Project::class, $this->registry->findConfigByParameterClass(ProjectParameter::class)?->getEntityClass());
        $this->assertNull($this->registry->findConfigByParameterClass(AbstractParameter::class));
    }

    public function testFindConfigByRouteBase(): void
    {
        $this->assertSame(StorageLocation::class, $this->registry->findConfigByRouteBase('store_location')?->getEntityClass());
        $this->assertNull($this->registry->findConfigByRouteBase('not_existing'));
    }

    public function testAttachmentFolder(): void
    {
        $this->assertSame('storelocation', $this->registry->findConfigByAttachmentClass(StorageLocationAttachment::class)?->getAttachmentFolder());
        $this->assertSame('part', $this->registry->getConfig(Part::class)->getAttachmentFolder());
    }

    public function testEveryConfigHasAnElementType(): void
    {
        foreach ($this->registry->getAllConfigs() as $class => $config) {
            $elementType = $config->getElementType();
            $this->assertSame($config, $this->registry->getConfigByElementType($elementType), $class);
        }
    }

    public function testElementTypeMapping(): void
    {
        $this->assertSame(ElementTypes::STORAGE_LOCATION, $this->registry->getConfig(StorageLocation::class)->getElementType());
        $this->assertSame(Project::class, $this->registry->getConfigByElementType(ElementTypes::PROJECT)->getEntityClass());
        //Part lots have no #[EntityConfig]
        $this->assertNull($this->registry->findConfigByElementType(ElementTypes::PART_LOT));
    }

    public function testGetConfigByElementTypeThrowsForUnconfiguredType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->registry->getConfigByElementType(ElementTypes::PART_LOT);
    }

    public function testResolveConcreteClass(): void
    {
        $this->assertSame(PartAttachment::class, $this->registry->resolveConcreteClass(Part::class, Attachment::class));
        $this->assertSame(LabelAttachment::class, $this->registry->resolveConcreteClass(LabelProfile::class, Attachment::class));
        $this->assertSame(ProjectParameter::class, $this->registry->resolveConcreteClass(Project::class, AbstractParameter::class));
        //Concrete classes are returned unchanged
        $this->assertSame(Category::class, $this->registry->resolveConcreteClass(Part::class, Category::class));
    }

    public function testResolveConcreteClassThrowsForUnsupportedOwner(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        //Label profiles have no parameters
        $this->registry->resolveConcreteClass(LabelProfile::class, AbstractParameter::class);
    }
}
