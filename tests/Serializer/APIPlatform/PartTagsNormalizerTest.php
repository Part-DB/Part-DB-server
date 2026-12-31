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


namespace App\Tests\Serializer\APIPlatform;

use App\Entity\Parts\AssociationType;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartAssociation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class PartTagsNormalizerTest extends KernelTestCase
{
    /**
     * Parts contained in other parts must be converted too, although the normalizer is already running for the outer part.
     */
    public function testEmbeddedPartsAndAssociations(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = $em->find(Part::class, 1)?->setTagNames(['b', 'a']);
        $other = $em->find(Part::class, 2);
        self::assertNotNull($part);
        self::assertNotNull($other);
        $part->addAssociatedPartsAsOwner((new PartAssociation())->setOther($other)->setType(AssociationType::SUPERSEDES));
        $em->flush();

        $normalizer = self::getContainer()->get('serializer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);
        $data = $normalizer->normalize($part, 'jsonld', [
            'groups' => ['part:read', 'api:basic:read', 'part_assoc:read'],
            'resource_class' => Part::class,
        ]);

        self::assertSame(['a', 'b'], $data['tags']);
        self::assertSame('supersedes', $data['associated_parts_as_owner'][0]['type']);
        self::assertSame(['Part2', 'test'], $data['associated_parts_as_owner'][0]['other']['tags']);
    }

    public function testExportKeepsText(): void
    {
        self::bootKernel();
        $part = self::getContainer()->get(EntityManagerInterface::class)->find(Part::class, 2);
        $normalizer = self::getContainer()->get('serializer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);

        self::assertSame('Part2,test', $normalizer->normalize($part, 'csv', ['groups' => ['extended']])['tags']);
    }
}
