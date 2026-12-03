<?php

declare(strict_types=1);

namespace App\Tests\Entity\ProjectSystem;

use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use PHPUnit\Framework\TestCase;

final class PlannedBuildTest extends TestCase
{
    public function testDefaults(): void
    {
        $plannedBuild = new PlannedBuild();

        $this->assertSame(PlannedBuildStatus::PLANNED, $plannedBuild->getStatus());
        $this->assertSame(1, $plannedBuild->getNumberOfBuilds());
        $this->assertCount(0, $plannedBuild->getReservations());
        //Only a built plan has a record of what was consumed
        $this->assertNull($plannedBuild->getBuiltParts());
    }

    public function testRequiredAmountIsRoundedForIntegerParts(): void
    {
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setNumberOfBuilds(3);

        $entry = new ProjectBOMEntry();
        $entry->setPart(new Part());
        $entry->setQuantity(1.5);

        //No unit: only whole numbers of parts exist, so 3 x 1.5 = 4.5 is rounded
        $this->assertEqualsWithDelta(5.0, $plannedBuild->getRequiredAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);

        $unit = new MeasurementUnit();
        $unit->setIsInteger(false);
        $float_part = new Part();
        $float_part->setPartUnit($unit);
        $entry->setPart($float_part);
        $this->assertEqualsWithDelta(4.5, $plannedBuild->getRequiredAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);
    }

    public function testReservedAmountIsSummedPerBomEntry(): void
    {
        $plannedBuild = new PlannedBuild();
        $part = new Part();

        $entry1 = new ProjectBOMEntry();
        $entry1->setPart($part);
        $entry2 = new ProjectBOMEntry();
        $entry2->setPart($part);

        $lot1 = new PartLot();
        $part->addPartLot($lot1);
        $lot2 = new PartLot();
        $part->addPartLot($lot2);

        $plannedBuild->addReservation(new PartLotReservation($plannedBuild, $entry1, $lot1, 2.0));
        $plannedBuild->addReservation(new PartLotReservation($plannedBuild, $entry1, $lot2, 3.0));
        $plannedBuild->addReservation(new PartLotReservation($plannedBuild, $entry2, $lot1, 7.0));

        $this->assertEqualsWithDelta(5.0, $plannedBuild->getReservedAmountForBOMEntry($entry1), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(7.0, $plannedBuild->getReservedAmountForBOMEntry($entry2), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $plannedBuild->getReservedAmountForBOMEntry(new ProjectBOMEntry()), PHP_FLOAT_EPSILON);
    }

    public function testReservationsOfAnotherPartDoNotCountForChangedBomEntry(): void
    {
        $plannedBuild = new PlannedBuild();
        $old_part = new Part();
        $new_part = new Part();

        $entry = new ProjectBOMEntry();
        $entry->setPart($old_part);

        $lot = new PartLot();
        $old_part->addPartLot($lot);
        $plannedBuild->addReservation(new PartLotReservation($plannedBuild, $entry, $lot, 5.0));
        $this->assertEqualsWithDelta(5.0, $plannedBuild->getReservedAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);

        //The BOM entry is changed to use another part: the reservation on the old part's lot must not cover it
        $entry->setPart($new_part);
        $this->assertEqualsWithDelta(0.0, $plannedBuild->getReservedAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);
    }

    public function testBuiltPartsSnapshot(): void
    {
        $plannedBuild = new PlannedBuild();
        $snapshot = [[
            'part_id' => 5,
            'part_name' => 'Resistor',
            'bom_entry_name' => null,
            'mountnames' => 'R1,R2',
            'needed' => 2.0,
            'lots' => [['name' => 'Box', 'storage_location' => 'Shelf', 'amount' => 2.0]],
        ]];

        $plannedBuild->setBuiltParts($snapshot);
        $this->assertSame($snapshot, $plannedBuild->getBuiltParts());
    }

    public function testCloneOfABomEntryDoesNotCopyReservations(): void
    {
        $plannedBuild = new PlannedBuild();
        $entry = new ProjectBOMEntry();
        $lot = new PartLot();
        $reservation = new PartLotReservation($plannedBuild, $entry, $lot, 2.0);
        $entry->addReservation($reservation);

        $clone = clone $entry;

        $this->assertCount(1, $entry->getReservations());
        $this->assertCount(0, $clone->getReservations());
    }
}
