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

namespace App\Tests\Serializer;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\ProjectAttachment;
use App\Entity\Attachments\TagAttachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parameters\TagParameter;
use App\Entity\Parts\Part;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;

/**
 * Ensures that the serializer types declared via #[DiscriminatorMapType] on the entities are registered.
 */
final class DiscriminatorMapTypeTest extends KernelTestCase
{
    /**
     * @return \Iterator<string, array{class-string, string, string, class-string}>
     */
    public static function typeProvider(): \Iterator
    {
        yield 'element' => [AbstractDBElement::class, 'type', 'part', Part::class];
        yield 'abstract element' => [AbstractDBElement::class, 'type', 'parameter', AbstractParameter::class];
        yield 'attachment as element' => [AbstractDBElement::class, 'type', 'project_attachment', ProjectAttachment::class];
        yield 'tag attachment as element' => [AbstractDBElement::class, 'type', 'tag_attachment', TagAttachment::class];
        yield 'attachment' => [Attachment::class, '_type', 'Project', ProjectAttachment::class];
        yield 'parameter' => [AbstractParameter::class, '_type', 'Tag', TagParameter::class];
    }

    #[DataProvider('typeProvider')]
    public function testTypeIsMapped(string $parent, string $typeProperty, string $type, string $expectedClass): void
    {
        $mapping = self::getContainer()->get(ClassDiscriminatorResolverInterface::class)->getMappingForClass($parent);

        self::assertNotNull($mapping);
        self::assertSame($typeProperty, $mapping->getTypeProperty());
        self::assertSame($expectedClass, $mapping->getClassForType($type));
    }

    public function testAllAttachmentsAndParametersHaveType(): void
    {
        $resolver = self::getContainer()->get(ClassDiscriminatorResolverInterface::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        foreach ([Attachment::class, AbstractParameter::class] as $root) {
            self::assertEqualsCanonicalizing(
                $em->getClassMetadata($root)->subClasses,
                array_values($resolver->getMappingForClass($root)->getTypesMapping())
            );
        }
    }
}
