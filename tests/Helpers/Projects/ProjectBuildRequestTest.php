<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Helpers\Projects;

use App\Helpers\Projects\PlannedProjectBuildRequest;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Helpers\Projects\ProjectBuildRequest;
use PHPUnit\Framework\TestCase;

final class ProjectBuildRequestTest extends TestCase
{

    /** @var Project */
    private Project $project1;
    /** @var ProjectBOMEntry */
    private ProjectBOMEntry $bom_entry1a;
    /** @var ProjectBOMEntry */
    private ProjectBOMEntry $bom_entry1b;
    /** @var ProjectBOMEntry */
    private ProjectBOMEntry $bom_entry1c;

    private PartLot $lot1a;
    private PartLot $lot1b;
    private PartLot $lot2;


    public function setUp(): void
    {
        $float_unit = new MeasurementUnit();
        $float_unit->setName('float');
        $float_unit->setUnit('f');
        $float_unit->setIsInteger(false);
        $float_unit->setUseSIPrefix(true);

        //Setup some example parts and part lots
        $part1 = new Part();
        $part1->setName('Part 1');
        $this->lot1a = new class extends PartLot {
            public function getID(): ?int
            {
                return 1;
            }
        };
        $part1->addPartLot($this->lot1a);
        $this->lot1a->setAmount(10);
        $this->lot1a->setDescription('Lot 1a');

        $this->lot1b = new class extends PartLot {
            public function getID(): ?int
            {
                return 2;
            }
        };
        $part1->addPartLot($this->lot1b);
        $this->lot1b->setAmount(20);
        $this->lot1b->setDescription('Lot 1b');

        $part2 = new Part();

        $part2->setName('Part 2');
        $part2->setPartUnit($float_unit);
        $this->lot2 = new class extends PartLot {
            public function getID(): ?int
            {
                return 3;
            }
        };;
        $part2->addPartLot($this->lot2);
        $this->lot2->setAmount(2.5);
        $this->lot2->setDescription('Lot 2');

        $this->bom_entry1a = new ProjectBOMEntry();
        $this->bom_entry1a->setPart($part1);
        $this->bom_entry1a->setQuantity(2);

        $this->bom_entry1b = new ProjectBOMEntry();
        $this->bom_entry1b->setPart($part2);
        $this->bom_entry1b->setQuantity(1.5);

        $this->bom_entry1c = new ProjectBOMEntry();
        $this->bom_entry1c->setName('Non-part BOM entry');
        $this->bom_entry1c->setQuantity(4);


        $this->project1 = new Project();
        $this->project1->setName('Project 1');
        $this->project1->addBomEntry($this->bom_entry1a);
        $this->project1->addBomEntry($this->bom_entry1b);
        $this->project1->addBomEntry($this->bom_entry1c);
    }

    public function testInitialization(): void
    {
        //The values should be already prefilled correctly
        $request = new ProjectBuildRequest($this->project1, 10);
        //We need totally 20: Take 10 from the first (maximum 10) and 10 from the second (maximum 20)
        $this->assertEqualsWithDelta(10.0, $request->getLotWithdrawAmount($this->lot1a), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(10.0, $request->getLotWithdrawAmount($this->lot1b), PHP_FLOAT_EPSILON);

        //If the needed amount is higher than the maximum, we should get the maximum
        $this->assertEqualsWithDelta(2.5, $request->getLotWithdrawAmount($this->lot2), PHP_FLOAT_EPSILON);
    }

    public function testGetNumberOfBuilds(): void
    {
        $build_request = new ProjectBuildRequest($this->project1, 5);
        $this->assertSame(5, $build_request->getNumberOfBuilds());
    }

    public function testGetProject(): void
    {
        $build_request = new ProjectBuildRequest($this->project1, 5);
        $this->assertEquals($this->project1, $build_request->getProject());
    }

    public function testGetNeededAmountForBOMEntry(): void
    {
        $build_request = new ProjectBuildRequest($this->project1, 5);
        $this->assertEqualsWithDelta(10.0, $build_request->getNeededAmountForBOMEntry($this->bom_entry1a), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(7.5, $build_request->getNeededAmountForBOMEntry($this->bom_entry1b), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(20.0, $build_request->getNeededAmountForBOMEntry($this->bom_entry1c), PHP_FLOAT_EPSILON);
    }

    public function testGetSetLotWithdrawAmount(): void
    {
        $build_request = new ProjectBuildRequest($this->project1, 5);

        //We can set the amount for a lot either via the lot object or via the ID
        $build_request->setLotWithdrawAmount($this->lot1a, 2);
        $build_request->setLotWithdrawAmount($this->lot1b->getID(), 3);

        //And it should be possible to get the amount via the lot object or via the ID
        $this->assertEqualsWithDelta(2.0, $build_request->getLotWithdrawAmount($this->lot1a->getID()), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(3.0, $build_request->getLotWithdrawAmount($this->lot1b), PHP_FLOAT_EPSILON);
    }

    public function testGetWithdrawAmountSum(): void
    {
        //The sum of all withdraw amounts for an BOM entry (over all lots of the associated part) should be correct
        $build_request = new ProjectBuildRequest($this->project1, 5);

        $build_request->setLotWithdrawAmount($this->lot1a, 2);
        $build_request->setLotWithdrawAmount($this->lot1b, 3);

        $this->assertEqualsWithDelta(5.0, $build_request->getWithdrawAmountSum($this->bom_entry1a), PHP_FLOAT_EPSILON);
        $build_request->setLotWithdrawAmount($this->lot2, 1.5);
        $this->assertEqualsWithDelta(1.5, $build_request->getWithdrawAmountSum($this->bom_entry1b), PHP_FLOAT_EPSILON);
    }

    /**
     * Regression test for issue #1613: Floating point inaccuracies (0.26 * 11 = 2.8600000000000003) must not cause
     * the needed amount to differ from the withdrawn amount entered by the user.
     */
    public function testFloatingPointInaccuracies(): void
    {
        $float_unit = new MeasurementUnit();
        $float_unit->setName('Liter');
        $float_unit->setUnit('l');
        $float_unit->setIsInteger(false);

        $part = new Part();
        $part->setPartUnit($float_unit);
        $lot_a = new class extends PartLot {
            public function getID(): ?int
            {
                return 10;
            }
        };
        $lot_a->setAmount(1.2);
        $part->addPartLot($lot_a);
        $lot_b = new class extends PartLot {
            public function getID(): ?int
            {
                return 11;
            }
        };
        $lot_b->setAmount(17.76);
        $part->addPartLot($lot_b);

        $bom_entry = new ProjectBOMEntry();
        $bom_entry->setPart($part);
        $bom_entry->setQuantity(0.26);

        $project = new Project();
        $project->addBomEntry($bom_entry);

        $request = new ProjectBuildRequest($project, 11);
        $this->assertSame(2.86, $request->getNeededAmountForBOMEntry($bom_entry));

        //The prefilled values must exactly match the needed amount
        $this->assertSame(1.2, $request->getLotWithdrawAmount($lot_a));
        $this->assertSame(1.66, $request->getLotWithdrawAmount($lot_b));
        $this->assertSame(2.86, $request->getWithdrawAmountSum($bom_entry));

        //Values entered by the user (as they come from the form) must also match exactly
        $request->setLotWithdrawAmount($lot_a, 0.0);
        $request->setLotWithdrawAmount($lot_b, 2.86);
        $this->assertSame(2.86, $request->getWithdrawAmountSum($bom_entry));
    }

    public function testBomEntriesUsingTheSamePartShareItsLots(): void
    {
        $second = (new ProjectBOMEntry())->setPart($this->bom_entry1a->getPart())->setQuantity(3);
        $this->project1->addBomEntry($second);
        $part = $this->bom_entry1a->getPart();

        $request = new ProjectBuildRequest($this->project1, 3);
        //3 x (2 + 3) = 15: 10 from the first lot, 5 from the second
        $this->assertEqualsWithDelta(15.0, $request->getNeededAmountForPart($part), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(10.0, $request->getLotWithdrawAmount($this->lot1a), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(5.0, $request->getLotWithdrawAmount($this->lot1b), PHP_FLOAT_EPSILON);

        $groups = $request->getPartGroups();
        $this->assertCount(2, $groups);
        $this->assertSame([$this->bom_entry1a, $second], $groups[0]['entries']);
        $this->assertSame([$this->lot1a, $this->lot1b, $this->lot2], $request->getUsedLots());
    }

    public function testUsedLotsOfProjectWithoutParts(): void
    {
        $this->assertSame([], (new ProjectBuildRequest(new Project(), 1))->getUsedLots());
    }

    public function testBuildsPartLotInFullLocationIsNotPreselected(): void
    {
        $full = (new PartLot())->setStorageLocation((new StorageLocation())->setIsFull(true));
        $free = new PartLot();
        $builds_part = (new Part())->addPartLot($full)->addPartLot($free);
        $project = new Project();
        $project->setBuildPart($builds_part);

        $this->assertSame($free, (new ProjectBuildRequest($project, 1))->getBuildsPartLot());
        $this->assertSame($free, (new PlannedProjectBuildRequest((new PlannedBuild())->setProject($project)))->getBuildsPartLot());
    }
}
