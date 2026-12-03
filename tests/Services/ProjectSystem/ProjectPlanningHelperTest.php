<?php

declare(strict_types=1);

namespace App\Tests\Services\ProjectSystem;

use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Helpers\Projects\BuildPlannedBuildRequest;
use App\Helpers\Projects\PlanProjectRequest;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A PartLot subclass with a settable, distinct fake ID - needed because PlanProjectRequest keys its per-lot
 * reservation amounts by lot ID, so (unlike the plain TestPartLot used in PartLotWithdrawAddHelperTest, which
 * hardcodes a single shared ID) multiple lots in the same test need distinct IDs.
 */
class TestPlanningPartLot extends PartLot
{
    public function __construct(private readonly int $fakeId)
    {
        parent::__construct();
    }

    public function getID(): ?int
    {
        return $this->fakeId;
    }
}

final class ProjectPlanningHelperTest extends WebTestCase
{
    private ProjectPlanningHelper $service;

    private Part $part;
    private Project $project;
    private ProjectBOMEntry $bomEntry;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(ProjectPlanningHelper::class);

        $this->part = new Part();

        $this->project = new Project();
        $this->bomEntry = new ProjectBOMEntry();
        $this->bomEntry->setPart($this->part);
        $this->bomEntry->setQuantity(3);
        $this->project->addBomEntry($this->bomEntry);
    }

    public function testCreatePlanReservesExactlyNeededAmountAcrossLots(): void
    {
        $lot1 = new TestPlanningPartLot(101);
        $lot1->setAmount(2);
        $this->part->addPartLot($lot1);

        $lot2 = new TestPlanningPartLot(102);
        $lot2->setAmount(5);
        $this->part->addPartLot($lot2);

        //Needed: quantity(3) * numberOfBuilds(1) = 3. Lot1 (available 2) is exhausted first, lot2 covers the rest (1).
        $request = new PlanProjectRequest($this->project, 1);
        $request->setName('Test plan');

        $plannedBuild = $this->service->createPlan($request);

        $this->assertSame(PlannedBuildStatus::PLANNED, $plannedBuild->getStatus());
        $this->assertSame('Test plan', $plannedBuild->getName());
        $this->assertCount(2, $plannedBuild->getReservations());

        $this->assertEqualsWithDelta(3.0, $plannedBuild->getReservedAmountForBOMEntry($this->bomEntry), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $lot1->getReservedAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $lot2->getReservedAmount(), PHP_FLOAT_EPSILON);

        //Reserving stock must never change the physical amount - only what's "available" changes
        $this->assertEqualsWithDelta(2.0, $lot1->getAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(5.0, $lot2->getAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $lot1->getAvailableAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(4.0, $lot2->getAvailableAmount(), PHP_FLOAT_EPSILON);
    }

    public function testDoBuildConsumesRequiredStockAndKeepsPlanAsBuiltHistory(): void
    {
        $lot = new TestPlanningPartLot(201);
        $lot->setAmount(5);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan A');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        //Needed: quantity(3) * numberOfBuilds(1) = 3 - fully reserved.
        $reservation = new PartLotReservation($plannedBuild, $this->bomEntry, $lot, 3.0);
        $plannedBuild->addReservation($reservation);
        $this->bomEntry->addReservation($reservation);
        $lot->addReservation($reservation);

        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));

        //A built plan is kept around (not deleted) as a historical record - only its status changes.
        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());
        $this->assertEqualsWithDelta(2.0, $lot->getAmount(), PHP_FLOAT_EPSILON);

        //The reservations are released: the stock was consumed, so nothing is held back anymore
        $this->assertCount(0, $plannedBuild->getReservations());
        $this->assertEqualsWithDelta(0.0, $lot->getReservedAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        //...but what was needed and consumed stays on the plan, as a snapshot
        $snapshot = $plannedBuild->getBuiltParts();
        $this->assertCount(1, $snapshot);
        $this->assertEqualsWithDelta(3.0, $snapshot[0]['needed'], PHP_FLOAT_EPSILON);
        $this->assertCount(1, $snapshot[0]['lots']);
        $this->assertEqualsWithDelta(3.0, $snapshot[0]['lots'][0]['amount'], PHP_FLOAT_EPSILON);
    }

    public function testDoBuildToppsUpShortfallFromStockAddedAfterPlanning(): void
    {
        $lot = new TestPlanningPartLot(204);
        //Only 2 available when planned, even though 3 are needed - planning allows this partial reservation.
        $lot->setAmount(2);
        $this->part->addPartLot($lot);

        $request = new PlanProjectRequest($this->project, 1);
        $request->setName('Partial plan');
        $plannedBuild = $this->service->createPlan($request);

        $this->assertEqualsWithDelta(2.0, $plannedBuild->getReservedAmountForBOMEntry($this->bomEntry), PHP_FLOAT_EPSILON);
        $this->assertNotEmpty($this->service->getMissingBomEntriesForPlan($plannedBuild));

        //Stock up: now there is enough to cover the shortfall, even though it was never actually reserved.
        $lot->setAmount(10);
        $this->assertEmpty($this->service->getMissingBomEntriesForPlan($plannedBuild));

        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));

        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());
        $this->assertEqualsWithDelta(7.0, $lot->getAmount(), PHP_FLOAT_EPSILON); //10 - 3 needed
    }

    public function testDoBuildThrowsWhenNotEnoughStockIsUsableEvenCountingReservation(): void
    {
        $lot = new TestPlanningPartLot(203);
        //Fully reserved for 2 (all of the lot's stock at the time), but 3 are needed - and nothing else is
        //available to make up the difference.
        $lot->setAmount(2);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan C');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $reservation = new PartLotReservation($plannedBuild, $this->bomEntry, $lot, 2.0);
        $plannedBuild->addReservation($reservation);
        $this->bomEntry->addReservation($reservation);
        $lot->addReservation($reservation);

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
    }

    public function testDoBuildThrowsWhenReservedLotLostStockToStocktakeWithNothingElseAvailable(): void
    {
        $lot = new TestPlanningPartLot(205);
        $lot->setAmount(3);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan D');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        //Fully reserved for the needed amount (3) at planning time...
        $reservation = new PartLotReservation($plannedBuild, $this->bomEntry, $lot, 3.0);
        $plannedBuild->addReservation($reservation);
        $this->bomEntry->addReservation($reservation);
        $lot->addReservation($reservation);

        //...but a stocktake since then reduced the lot's physical stock below what is reserved on it, and
        //there is no other lot to make up the difference - this must still block the build, even though the
        //reservation itself was never short.
        $lot->setAmount(1);

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
    }

    public function testDoBuildThrowsWhenPlanIsNotInPlannedStatus(): void
    {
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setStatus(PlannedBuildStatus::CANCELLED);

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
    }

    public function testPartWithoutLotsIsStillListedAndBuildableOnceItHasStock(): void
    {
        //A part without any lot: nothing can be reserved for it, but it still has to show up in the list
        $request = new PlanProjectRequest($this->project, 1);
        $request->setName('Plan without lots');
        $plannedBuild = $this->service->createPlan($request);

        $this->assertCount(0, $plannedBuild->getReservations());

        $rows = $this->service->getPartRows($plannedBuild);
        $this->assertCount(1, $rows);
        $this->assertSame($this->part, $rows[0]->part);
        $this->assertEqualsWithDelta(3.0, $rows[0]->needed, PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $rows[0]->reserved, PHP_FLOAT_EPSILON);
        $this->assertSame([], $rows[0]->lots);
        $this->assertTrue($rows[0]->missing);
        $this->assertNotEmpty($this->service->getMissingBomEntriesForPlan($plannedBuild));

        //Later a lot is added: the part is still listed, and now the plan can be built from that stock
        $lot = new TestPlanningPartLot(301);
        $lot->setAmount(10);
        $this->part->addPartLot($lot);

        $rows = $this->service->getPartRows($plannedBuild);
        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]->missing);
        $this->assertEmpty($this->service->getMissingBomEntriesForPlan($plannedBuild));

        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());
        $this->assertEqualsWithDelta(7.0, $lot->getAmount(), PHP_FLOAT_EPSILON);

        //The built plan keeps listing the part, now with the consumed amount from the lot
        $rows = $this->service->getPartRows($plannedBuild);
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(3.0, $rows[0]->reserved, PHP_FLOAT_EPSILON);
        $this->assertCount(1, $rows[0]->lots);
    }

    public function testGetPartRowsCanBeSorted(): void
    {
        $project = new Project();
        $entries = [];
        foreach ([['Bravo', 5.0, 4.0], ['alpha', 1.0, 9.0], ['Charlie', 3.0, 1.0]] as [$name, $quantity, $stock]) {
            $part = new Part();
            $part->setName($name);
            $lot = new TestPlanningPartLot(400 + count($entries));
            $lot->setAmount($stock);
            $part->addPartLot($lot);

            $entry = new ProjectBOMEntry();
            $entry->setPart($part);
            $entry->setQuantity($quantity);
            $project->addBomEntry($entry);
            $entries[] = $entry;
        }

        $request = new PlanProjectRequest($project, 1);
        $request->setName('Sorting');
        $plannedBuild = $this->service->createPlan($request);

        $names = static fn (array $rows): array => array_map(static fn ($row): string => $row->partName, $rows);

        $this->assertSame(['alpha', 'Bravo', 'Charlie'], $names($this->service->getPartRows($plannedBuild, 'name')));
        $this->assertSame(['Charlie', 'Bravo', 'alpha'], $names($this->service->getPartRows($plannedBuild, 'name', false)));
        $this->assertSame(['alpha', 'Charlie', 'Bravo'], $names($this->service->getPartRows($plannedBuild, 'needed')));
        //Reserved: alpha 1, Charlie 1 (only 1 in stock), Bravo 4 (only 4 in stock) - equal values are ordered by
        //name, so descending is the exact reverse of ascending
        $this->assertSame(['alpha', 'Charlie', 'Bravo'], $names($this->service->getPartRows($plannedBuild, 'reserved')));
        $this->assertSame(['Bravo', 'Charlie', 'alpha'], $names($this->service->getPartRows($plannedBuild, 'reserved', false)));
        //Stock: Charlie 1, Bravo 4, alpha 9
        $this->assertSame(['Charlie', 'Bravo', 'alpha'], $names($this->service->getPartRows($plannedBuild, 'amount')));
        //Unknown sort keys fall back to the name
        $this->assertSame(['alpha', 'Bravo', 'Charlie'], $names($this->service->getPartRows($plannedBuild, 'bogus')));
    }

    public function testShortfallIsZeroWhenStockIsAvailable(): void
    {
        $lot = new TestPlanningPartLot(501);
        $lot->setAmount(100);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $this->assertEqualsWithDelta(0.0, $this->service->getShortfallForBomEntry($plannedBuild, $this->bomEntry), PHP_FLOAT_EPSILON);

        $lot->setAmount(1);
        $this->assertEqualsWithDelta(2.0, $this->service->getShortfallForBomEntry($plannedBuild, $this->bomEntry), PHP_FLOAT_EPSILON);
    }

    public function testCancelReleasesReservationsWithoutChangingStock(): void
    {
        $lot = new TestPlanningPartLot(202);
        $lot->setAmount(5);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan B');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $reservation = new PartLotReservation($plannedBuild, $this->bomEntry, $lot, 5.0);
        $plannedBuild->addReservation($reservation);
        $this->bomEntry->addReservation($reservation);
        $lot->addReservation($reservation);

        $this->service->cancel($plannedBuild);

        $this->assertSame(PlannedBuildStatus::CANCELLED, $plannedBuild->getStatus());
        //Cancelling must restore inventory to exactly the pre-plan state - amount is untouched, only the
        //reservation is gone
        $this->assertEqualsWithDelta(5.0, $lot->getAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $lot->getReservedAmount(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(5.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);
        $this->assertCount(0, $plannedBuild->getReservations());
    }

    public function testCancelThrowsWhenPlanIsNotInPlannedStatus(): void
    {
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setStatus(PlannedBuildStatus::BUILT);

        $this->expectException(\RuntimeException::class);
        $this->service->cancel($plannedBuild);
    }

    private function reserve(PlannedBuild $plan, ProjectBOMEntry $entry, PartLot $lot, float $amount): void
    {
        $reservation = new PartLotReservation($plan, $entry, $lot, $amount);
        $plan->addReservation($reservation);
        $entry->addReservation($reservation);
        $lot->addReservation($reservation);
    }

    public function testExpiredLotDoesNotCountAsUsableStock(): void
    {
        $lot = new TestPlanningPartLot(401);
        $lot->setAmount(5);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan expired');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);
        $this->reserve($plannedBuild, $this->bomEntry, $lot, 3.0);

        $this->assertTrue($this->service->isFullyReserved($plannedBuild));

        //The lot expires after planning: its (reserved) stock must not be used anymore
        $lot->setExpirationDate(new \DateTimeImmutable('-1 day'));
        $this->assertFalse($this->service->isFullyReserved($plannedBuild));
        $this->assertEqualsWithDelta(3.0, $this->service->getShortfallForBomEntry($plannedBuild, $this->bomEntry), PHP_FLOAT_EPSILON);

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
    }

    public function testReservationOfAnotherPartDoesNotHideShortage(): void
    {
        $old_part = new Part();
        $old_lot = new TestPlanningPartLot(411);
        $old_lot->setAmount(5);
        $old_part->addPartLot($old_lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan changed part');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        //Reserved while the BOM entry still used the old part...
        $this->bomEntry->setPart($old_part);
        $this->reserve($plannedBuild, $this->bomEntry, $old_lot, 3.0);
        $this->assertTrue($this->service->isFullyReserved($plannedBuild));

        //...then it is changed to a part without any stock: the old reservation must not cover it
        $this->bomEntry->setPart($this->part);
        $this->assertSame([$this->bomEntry], $this->service->getMissingBomEntriesForPlan($plannedBuild));
    }

    public function testOverReservedLotDoesNotReduceStockOfOtherLots(): void
    {
        $lot1 = new TestPlanningPartLot(421);
        $lot1->setAmount(2);
        $this->part->addPartLot($lot1);
        $lot2 = new TestPlanningPartLot(422);
        $lot2->setAmount(3);
        $this->part->addPartLot($lot2);

        //Another plan reserved more of lot 1 than it has (e.g. a stocktake reduced it afterwards)
        $other = new PlannedBuild();
        $other->setProject($this->project)->setNumberOfBuilds(1);
        $this->reserve($other, $this->bomEntry, $lot1, 5.0);
        $this->assertLessThan(0, $lot1->getAvailableAmount());

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan over-reserved');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        //The 3 free pieces of lot 2 are enough for the 3 needed ones
        $this->assertTrue($this->service->isFullyReserved($plannedBuild));

        $withdrawals = $this->service->getPlannedWithdrawals($plannedBuild);
        $this->assertCount(1, $withdrawals);
        $this->assertCount(1, $withdrawals[0]['lots']);
        $this->assertSame($lot2, $withdrawals[0]['lots'][0]['lot']);
        $this->assertEqualsWithDelta(3.0, $withdrawals[0]['lots'][0]['amount'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $withdrawals[0]['remaining'], PHP_FLOAT_EPSILON);
    }

    public function testPlannedWithdrawalsDoNotAssignTheSameStockToTwoBomEntries(): void
    {
        $lot = new TestPlanningPartLot(431);
        $lot->setAmount(4);
        $this->part->addPartLot($lot);

        //Second BOM entry of the same part, needing 3 as well: 4 pieces can not cover 3 + 3
        $second = new ProjectBOMEntry();
        $second->setPart($this->part);
        $second->setQuantity(3);
        $this->project->addBomEntry($second);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan twice');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $withdrawals = $this->service->getPlannedWithdrawals($plannedBuild);
        $this->assertCount(2, $withdrawals);
        $this->assertEqualsWithDelta(0.0, $withdrawals[0]['remaining'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $withdrawals[1]['remaining'], PHP_FLOAT_EPSILON);

        //The shortage checks use the same shared allocation, so the shortage of the second entry is reported
        $this->assertSame([$second], $this->service->getMissingBomEntriesForPlan($plannedBuild));
        $this->assertFalse($this->service->isFullyReserved($plannedBuild));

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
    }

    public function testReservedLotIsUsedBeforeOtherLots(): void
    {
        //A big free lot comes first, but the plan has reserved its stock on the second lot
        $free_lot = new TestPlanningPartLot(441);
        $free_lot->setAmount(100);
        $this->part->addPartLot($free_lot);
        $reserved_lot = new TestPlanningPartLot(442);
        $reserved_lot->setAmount(3);
        $this->part->addPartLot($reserved_lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan reserved first');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);
        $this->reserve($plannedBuild, $this->bomEntry, $reserved_lot, 3.0);

        $withdrawals = $this->service->getPlannedWithdrawals($plannedBuild);
        $this->assertCount(1, $withdrawals[0]['lots']);
        $this->assertSame($reserved_lot, $withdrawals[0]['lots'][0]['lot']);
        $this->assertEqualsWithDelta(3.0, $withdrawals[0]['lots'][0]['amount'], PHP_FLOAT_EPSILON);
    }

    public function testLotsThatMayNotBeUsedAreSkipped(): void
    {
        $other_owners_lot = new TestPlanningPartLot(451);
        $other_owners_lot->setAmount(10);
        $this->part->addPartLot($other_owners_lot);
        $own_lot = new TestPlanningPartLot(452);
        $own_lot->setAmount(3);
        $this->part->addPartLot($own_lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan filtered');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $only_own = static fn (PartLot $lot): bool => $lot === $own_lot;
        $withdrawals = $this->service->getPlannedWithdrawals($plannedBuild, $only_own);
        $this->assertSame($own_lot, $withdrawals[0]['lots'][0]['lot']);
        $this->assertTrue($this->service->isFullyReserved($plannedBuild, $only_own));

        //If no lot may be used, nothing can be built
        $this->assertFalse($this->service->isFullyReserved($plannedBuild, static fn (PartLot $lot): bool => false));
        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild), static fn (PartLot $lot): bool => false);
    }

    public function testDecimalStockThatExactlyCoversTheNeedCanBeBuilt(): void
    {
        $unit = new MeasurementUnit();
        $unit->setIsInteger(false);
        $this->part->setPartUnit($unit);
        $this->bomEntry->setQuantity(0.8);

        $lot1 = new TestPlanningPartLot(461);
        $lot1->setAmount(0.7);
        $this->part->addPartLot($lot1);
        $lot2 = new TestPlanningPartLot(462);
        $lot2->setAmount(0.1);
        $this->part->addPartLot($lot2);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan decimal');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        //0.8 - 0.7 - 0.1 is not exactly 0 with floating point numbers
        $this->assertTrue($this->service->isFullyReserved($plannedBuild));
        $this->service->doBuild(new BuildPlannedBuildRequest($plannedBuild));
        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());
    }

    public function testCompletionDateIsSetWhenBuiltOrCancelled(): void
    {
        $lot = new TestPlanningPartLot(471);
        $lot->setAmount(10);
        $this->part->addPartLot($lot);

        $built = new PlannedBuild();
        $built->setName('Plan completed');
        $built->setProject($this->project)->setNumberOfBuilds(1);
        $this->assertNull($built->getCompletedAt());
        $this->service->doBuild(new BuildPlannedBuildRequest($built));
        $this->assertInstanceOf(\DateTimeImmutable::class, $built->getCompletedAt());

        $cancelled = new PlannedBuild();
        $cancelled->setProject($this->project)->setNumberOfBuilds(1);
        $this->service->cancel($cancelled);
        $this->assertInstanceOf(\DateTimeImmutable::class, $cancelled->getCompletedAt());
    }

    public function testPlanNameIsValidated(): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);

        $request = new PlanProjectRequest($this->project, 1);
        $request->setName(str_repeat('a', 256));
        $this->assertContains('name', array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($validator->validate($request))));

        $request->setName('');
        $this->assertContains('name', array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($validator->validate($request))));

        $request->setName('Valid name');
        $this->assertNotContains('name', array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($validator->validate($request))));
    }
}
