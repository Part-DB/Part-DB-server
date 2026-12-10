<?php

declare(strict_types=1);

namespace App\Tests\Helpers\Projects;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Helpers\Projects\PlanProjectRequest;
use PHPUnit\Framework\TestCase;

final class PlanProjectRequestTest extends TestCase
{
    private function createLot(int $id, float $amount): PartLot
    {
        $lot = new class ($id) extends PartLot {
            public function __construct(private readonly int $fakeId)
            {
                parent::__construct();
            }

            public function getID(): ?int
            {
                return $this->fakeId;
            }
        };
        $lot->setAmount($amount);

        return $lot;
    }

    public function testNumberOfBuildsMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PlanProjectRequest(new Project(), 0);
    }

    public function testStockIsReservedInOrderAndLimitedToWhatIsAvailable(): void
    {
        $part = new Part();
        $lot1 = $this->createLot(1, 2);
        $lot2 = $this->createLot(2, 10);
        $part->addPartLot($lot1);
        $part->addPartLot($lot2);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(3);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 2);

        //6 are needed: 2 from the first lot, the remaining 4 from the second one
        $this->assertEqualsWithDelta(6.0, $request->getNeededAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $request->getLotReservationAmount($lot1), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(4.0, $request->getLotReservationAmount($lot2), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(6.0, $request->getReservationAmountSumForPart($entry->getPart()), PHP_FLOAT_EPSILON);
    }

    public function testStockThatIsAlreadyReservedIsNotReservedAgain(): void
    {
        $part = new Part();
        $lot = $this->createLot(1, 5);
        $part->addPartLot($lot);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(5);
        $project->addBomEntry($entry);

        //4 of the 5 are already reserved by another plan
        $other_plan = new PlannedBuild();
        $lot->addReservation(new PartLotReservation($other_plan, $entry, $lot, 4.0));

        $request = new PlanProjectRequest($project, 1);
        $this->assertEqualsWithDelta(1.0, $request->getLotReservationAmount($lot), PHP_FLOAT_EPSILON);
    }

    public function testPartWithoutLotsHasNothingToReserve(): void
    {
        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart(new Part());
        $entry->setQuantity(1);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 1);

        $this->assertSame([], $request->getPartLotsForBOMEntry($entry));
        $this->assertEqualsWithDelta(0.0, $request->getReservationAmountSumForPart($entry->getPart()), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $request->getNeededAmountForBOMEntry($entry), PHP_FLOAT_EPSILON);
    }

    public function testLotsWithUnknownInstockAreNotUsed(): void
    {
        $part = new Part();
        $lot = $this->createLot(1, 5);
        $lot->setInstockUnknown(true);
        $part->addPartLot($lot);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(1);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 1);
        $this->assertSame([], array_values($request->getPartLotsForBOMEntry($entry)));
    }

    public function testFractionalReservationsAreRoundedPerLotForWholeNumberParts(): void
    {
        $part = new Part();
        $lot1 = $this->createLot(1, 5);
        $lot2 = $this->createLot(2, 5);
        $part->addPartLot($lot1);
        $part->addPartLot($lot2);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(1);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 1);
        $request->setLotReservationAmount($lot1, 0.6);
        $request->setLotReservationAmount($lot2->getID(), 0.6);

        //Each lot holds back whole pieces (see PartLot::getReservedAmount()), so each 0.6 counts as 1
        $this->assertEqualsWithDelta(1.0, $request->getLotReservationAmount($lot1), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $request->getLotReservationAmount($lot2), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $request->getReservationAmountSumForPart($entry->getPart()), PHP_FLOAT_EPSILON);
    }

    public function testExpiredLotsAreNotReservedFrom(): void
    {
        $part = new Part();
        $expired = $this->createLot(1, 10);
        $expired->setExpirationDate(new \DateTimeImmutable('-1 day'));
        $usable = $this->createLot(2, 10);
        $part->addPartLot($expired);
        $part->addPartLot($usable);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(3);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 1);
        $this->assertSame([$usable], $request->getPartLotsForPart($part));
        $this->assertEqualsWithDelta(3.0, $request->getLotReservationAmount($usable), PHP_FLOAT_EPSILON);
    }

    public function testLotsThatMayNotBeReservedFromGetNoDefaultAmount(): void
    {
        $part = new Part();
        $other_owners_lot = $this->createLot(1, 10);
        $own_lot = $this->createLot(2, 10);
        $part->addPartLot($other_owners_lot);
        $part->addPartLot($own_lot);

        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(3);
        $project->addBomEntry($entry);

        $request = new PlanProjectRequest($project, 1, static fn (PartLot $lot): bool => $lot === $own_lot);
        $this->assertEqualsWithDelta(0.0, $request->getLotReservationAmount($other_owners_lot), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(3.0, $request->getLotReservationAmount($own_lot), PHP_FLOAT_EPSILON);
    }

    public function testBomEntriesUsingTheSamePartShareItsLots(): void
    {
        $part = new Part();
        $lot1 = $this->createLot(1, 4);
        $lot2 = $this->createLot(2, 10);
        $part->addPartLot($lot1);
        $part->addPartLot($lot2);

        $project = new Project();
        $entry1 = new ProjectBOMEntry();
        $entry1->setPart($part);
        $entry1->setQuantity(3);
        $project->addBomEntry($entry1);
        $entry2 = new ProjectBOMEntry();
        $entry2->setPart($part);
        $entry2->setQuantity(2);
        $project->addBomEntry($entry2);

        $request = new PlanProjectRequest($project, 1);

        //One group for the part, needing 3 + 2
        $groups = $request->getPartGroups();
        $this->assertCount(1, $groups);
        $this->assertSame([$entry1, $entry2], $groups[0]['entries']);
        $this->assertEqualsWithDelta(5.0, $request->getNeededAmountForPart($part), PHP_FLOAT_EPSILON);

        //4 from the first lot, 1 from the second one
        $this->assertEqualsWithDelta(4.0, $request->getLotReservationAmount($lot1), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $request->getLotReservationAmount($lot2), PHP_FLOAT_EPSILON);

        //Distributed over the entries: entry 1 gets 3 of lot 1, entry 2 gets the remaining 1 of lot 1 and 1 of lot 2
        $reservations = array_map(static fn (array $r): array => [$r['bomEntry'], $r['lot'], $r['amount']], $request->getReservationsForPart($part));
        $this->assertSame([[$entry1, $lot1, 3.0], [$entry2, $lot1, 1.0], [$entry2, $lot2, 1.0]], $reservations);
    }

    public function testNumberOfBuildsIsLimited(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PlanProjectRequest(new Project(), PlanProjectRequest::MAX_NUMBER_OF_BUILDS + 1);
    }
}
