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

namespace App\Tests\Entity\ProjectSystem;

use App\Entity\ProjectSystem\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProjectIpnTest extends KernelTestCase
{
    public function testIpnIsTrimmedAndEmptyMeansNone(): void
    {
        $project = new Project();
        $this->assertNull($project->getIpn());

        $project->setIpn(' 68494651 ');
        $this->assertSame('68494651', $project->getIpn());

        $project->setIpn('');
        $this->assertNull($project->getIpn());

        $project->setIpn('68494651');
        $project->setIpn(null);
        $this->assertNull($project->getIpn());
    }

    public function testIpnMustBeUniqueAmongProjects(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $validator = self::getContainer()->get(ValidatorInterface::class);

        $existing = new Project();
        $existing->setName('Existing project');
        $existing->setIpn('68494651');
        $em->persist($existing);
        $em->flush();

        $duplicate = new Project();
        $duplicate->setName('Other project');
        $duplicate->setIpn('68494651');
        $violations = $validator->validate($duplicate);
        $this->assertCount(1, $violations);
        $this->assertSame('ipn', $violations[0]->getPropertyPath());

        //Several projects without an IPN are fine
        $withoutIpn1 = new Project();
        $withoutIpn1->setName('Without IPN 1');
        $em->persist($withoutIpn1);
        $em->flush();
        $withoutIpn2 = new Project();
        $withoutIpn2->setName('Without IPN 2');
        $this->assertCount(0, $validator->validate($withoutIpn2));
    }
}
