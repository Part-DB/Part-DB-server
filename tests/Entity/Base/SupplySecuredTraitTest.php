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

namespace App\Tests\Entity\Base;

use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use PHPUnit\Framework\TestCase;

final class SupplySecuredTraitTest extends TestCase
{
    public function testDefaults(): void
    {
        foreach ([new Part(), new Project()] as $element) {
            $this->assertNull($element->getSupplySecuredUntil());
            $this->assertSame('', $element->getSupplySecuredNote());
            $this->assertFalse($element->isSupplySecuredExpired());
        }
    }

    public function testSetSupplySecuredUntilConvertsMutableDates(): void
    {
        $part = new Part();
        $part->setSupplySecuredUntil(new \DateTime('2029-12-31'));
        $this->assertInstanceOf(\DateTimeImmutable::class, $part->getSupplySecuredUntil());
        $this->assertSame('2029-12-31', $part->getSupplySecuredUntil()->format('Y-m-d'));

        //Only the calendar day is kept, stored as midnight UTC
        $part->setSupplySecuredUntil(new \DateTimeImmutable('2029-12-31 23:30', new \DateTimeZone('Europe/Berlin')));
        $this->assertSame('2029-12-31 00:00 UTC', $part->getSupplySecuredUntil()->format('Y-m-d H:i T'));

        $part->setSupplySecuredUntil(null);
        $this->assertNull($part->getSupplySecuredUntil());
    }

    public function testSetSupplySecuredNote(): void
    {
        $project = new Project();
        $project->setSupplySecuredNote('Stock held by the manufacturing partner');
        $this->assertSame('Stock held by the manufacturing partner', $project->getSupplySecuredNote());
        $project->setSupplySecuredNote(null);
        $this->assertSame('', $project->getSupplySecuredNote());
    }

    public function testIsSupplySecuredExpired(): void
    {
        $part = new Part();
        $part->setSupplySecuredUntil(new \DateTimeImmutable('2029-12-31', new \DateTimeZone('UTC')));

        $this->assertFalse($part->isSupplySecuredExpired(new \DateTimeImmutable('2029-12-30')));
        //The supply is secured until the end of the day
        $this->assertFalse($part->isSupplySecuredExpired(new \DateTimeImmutable('2029-12-31')));
        $this->assertTrue($part->isSupplySecuredExpired(new \DateTimeImmutable('2030-01-01')));
    }
}
