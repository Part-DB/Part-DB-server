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
use App\Exceptions\StockConflictException;
use App\Helpers\Projects\PlannedProjectBuildRequest;
use App\Helpers\Projects\PlanProjectRequest;
use App\Services\Formatters\AmountFormatter;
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

        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));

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

        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));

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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
    }

    public function testDoBuildThrowsWhenPlanIsNotInPlannedStatus(): void
    {
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setStatus(PlannedBuildStatus::CANCELLED);

        $this->expectException(\RuntimeException::class);
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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

        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild), static fn (PartLot $lot): bool => false);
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
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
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
        $this->service->doBuild(new PlannedProjectBuildRequest($built));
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

    /**
     * Reserves the given amounts on new lots (with the given stock each) for a plan of one build, with the part
     * counted in a fractional unit.
     * @param  list<array{0: float, 1: float}>  $lots [stock, reserved amount] for every lot
     */
    private function createPlanWithFractionalReservations(array $lots): PlannedBuild
    {
        $unit = new MeasurementUnit();
        $unit->setIsInteger(false);
        $this->part->setPartUnit($unit);
        $this->bomEntry->setQuantity(1);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan unit change');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        foreach ($lots as $index => [$stock, $reserved]) {
            $lot = new TestPlanningPartLot(480 + $index);
            $lot->setAmount($stock);
            $this->part->addPartLot($lot);

            $reservation = new PartLotReservation($plannedBuild, $this->bomEntry, $lot, $reserved);
            $plannedBuild->addReservation($reservation);
            $this->bomEntry->addReservation($reservation);
            $lot->addReservation($reservation);
        }

        return $plannedBuild;
    }

    public function testFractionalReservationsAreOnlyUsedInWholePiecesAfterTheUnitChanged(): void
    {
        $plannedBuild = $this->createPlanWithFractionalReservations([[1.0, 0.4], [1.0, 0.3], [1.0, 0.3]]);
        $this->assertTrue($this->service->isFullyReserved($plannedBuild));

        //The part is counted in whole pieces now
        $this->part->setPartUnit(null);

        //The fractional reservations together would cover the one piece, but nothing would actually be withdrawn
        //(withdraw() rounds 0.4 and 0.3 to 0). So a whole piece is taken from one lot instead.
        $allocations = $this->service->getPlannedWithdrawals($plannedBuild);
        $this->assertCount(1, $allocations);
        $this->assertEqualsWithDelta(0.0, $allocations[0]['remaining'], PHP_FLOAT_EPSILON);
        foreach ($allocations[0]['lots'] as $used) {
            $this->assertEqualsWithDelta(round($used['amount']), $used['amount'], PHP_FLOAT_EPSILON);
        }

        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());

        //Exactly the one needed piece was consumed
        $this->assertEqualsWithDelta(2.0, $this->part->getAmountSum(), PHP_FLOAT_EPSILON);
    }

    public function testFractionalStockDoesNotCountAsWholePiecesAfterTheUnitChanged(): void
    {
        //Only fractions of a piece are in stock (and reserved)
        $plannedBuild = $this->createPlanWithFractionalReservations([[0.4, 0.4], [0.3, 0.3], [0.3, 0.3]]);
        $this->assertTrue($this->service->isFullyReserved($plannedBuild));

        $this->part->setPartUnit(null);

        //No whole piece can be withdrawn, so the plan can not be built anymore
        $this->assertFalse($this->service->isFullyReserved($plannedBuild));
        $this->assertEqualsWithDelta(1.0, $this->service->getShortfallForBomEntry($plannedBuild, $this->bomEntry), PHP_FLOAT_EPSILON);

        try {
            $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
            $this->fail('The plan must not be built, as nothing would be consumed');
        } catch (\RuntimeException) {
            $this->assertSame(PlannedBuildStatus::PLANNED, $plannedBuild->getStatus());
            $this->assertCount(3, $plannedBuild->getReservations());
        }
    }

    public function testBuiltPartsKeepTheUnitTheAmountsWereRecordedIn(): void
    {
        $unit = new MeasurementUnit();
        $unit->setUnit('m');
        $unit->setIsInteger(false);
        $this->part->setPartUnit($unit);
        $this->part->setName('Cable');
        $this->bomEntry->setQuantity(0.25);

        $lot = new TestPlanningPartLot(491);
        $lot->setAmount(2);
        $this->part->addPartLot($lot);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan with unit');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));

        $snapshot = $plannedBuild->getBuiltParts();
        $this->assertSame(['symbol' => 'm', 'is_integer' => false, 'use_si_prefix' => false], $snapshot[0]['unit']);

        //The part is not in the database (like a deleted part), so the history can only use the recorded unit
        $rows = $this->service->getPartRows($plannedBuild);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->part);

        $formatter = self::getContainer()->get(AmountFormatter::class);
        $this->assertSame('0.25 m', $formatter->format($rows[0]->needed, null, $rows[0]->amountFormat));
        $this->assertSame('0.25 m', $formatter->format($rows[0]->reserved, null, $rows[0]->amountFormat));
        $this->assertSame('0.25 m', $formatter->format($rows[0]->lots[0]['amount'], null, $rows[0]->amountFormat));

        //Snapshots recorded without a unit (of deleted parts) at least do not round fractions away
        $legacy_snapshot = $snapshot;
        unset($legacy_snapshot[0]['unit']);
        $plannedBuild->setBuiltParts($legacy_snapshot);
        $rows = $this->service->getPartRows($plannedBuild);
        $this->assertSame('0.25', $formatter->format($rows[0]->needed, null, $rows[0]->amountFormat));
    }

    public function testProjectWithoutPartBomEntriesIsPlannable(): void
    {
        $project = new Project();
        $entry = new ProjectBOMEntry();
        $entry->setName('Screws');
        $entry->setQuantity(4);
        $project->addBomEntry($entry);

        //Nothing has to be reserved, like it can be built any number of times
        $this->assertSame(PHP_INT_MAX, $this->service->getMaximumPlannableCount($project));
        $this->assertTrue($this->service->isProjectPlannable($project, 100));
        $this->assertSame([], $this->service->getNonPlannableProjectBomEntries($project, 100));
    }

    public function testPlanWithoutProjectCanNotBeBuilt(): void
    {
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan without project');

        //Without its project, it is unknown what it needs, so it must not be marked as built without consuming anything
        $this->assertFalse($this->service->isFullyReserved($plannedBuild));
        try {
            $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
            $this->fail('A plan without project must not be built');
        } catch (StockConflictException) {
            $this->assertSame(PlannedBuildStatus::PLANNED, $plannedBuild->getStatus());
        }
    }

    public function testStockPromisedToOtherPlansIsNotUsedTwice(): void
    {
        $lot = new TestPlanningPartLot(501);
        $lot->setAmount(5);
        $this->part->addPartLot($lot);

        $first = new PlannedBuild();
        $first->setProject($this->project)->setNumberOfBuilds(1);
        $second = new PlannedBuild();
        $second->setProject($this->project)->setNumberOfBuilds(1);

        //Each plan on its own can be built from the 5 pieces that are not reserved
        $this->assertEqualsWithDelta(0.0, $this->service->getPlannedWithdrawals($second)[0]['remaining'], PHP_FLOAT_EPSILON);

        //But not both of them: the first plan takes 3 of them, so only 2 are left for the second one
        $promised = [];
        $this->assertEqualsWithDelta(0.0, $this->service->getPlannedWithdrawals($first, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $this->service->getPlannedWithdrawals($second, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);
    }

    public function testDecimalStockLeftByOtherReservationsCanBeBuilt(): void
    {
        $unit = new MeasurementUnit();
        $unit->setIsInteger(false);
        $this->part->setPartUnit($unit);
        $this->bomEntry->setQuantity(0.2);

        $lot = new TestPlanningPartLot(511);
        $lot->setAmount(0.3);
        $this->part->addPartLot($lot);

        //Another plan reserved 0.1 of the lot, which leaves 0.2 (0.3 - 0.1 is not exactly 0.2 with floating point numbers)
        $other = new PlannedBuild();
        $other->setProject($this->project)->setNumberOfBuilds(1);
        $reservation = new PartLotReservation($other, $this->bomEntry, $lot, 0.1);
        $other->addReservation($reservation);
        $lot->addReservation($reservation);

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('Plan decimal leftover');
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $this->assertTrue($this->service->isFullyReserved($plannedBuild));
        $this->service->doBuild(new PlannedProjectBuildRequest($plannedBuild));
        $this->assertSame(PlannedBuildStatus::BUILT, $plannedBuild->getStatus());
        $this->assertEqualsWithDelta(0.1, $lot->getAmount(), 1e-9);
    }

    public function testLotsMovedToAnotherPartAreNotUsed(): void
    {
        $lot = new TestPlanningPartLot(521);
        $lot->setAmount(5);
        $this->part->addPartLot($lot);
        //E.g. moved by another request and reloaded while locking: the collection of the part still contains it
        $lot->setPart(new Part());

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(1);

        $this->assertEqualsWithDelta(3.0, $this->service->getPlannedWithdrawals($plannedBuild)[0]['remaining'], PHP_FLOAT_EPSILON);
        $this->assertSame([], $this->service->getPlannedWithdrawals($plannedBuild)[0]['lots']);
    }

    public function testFloatingPointNoiseIsNotMissing(): void
    {
        $unit = new MeasurementUnit();
        $unit->setIsInteger(false);
        $this->part->setPartUnit($unit);
        $this->bomEntry->setQuantity(0.1);
        $lot = new TestPlanningPartLot(531);
        $lot->setAmount(0.3);
        $this->part->addPartLot($lot);

        //0.1 * 3 is not exactly 0.3 with floating point numbers, but exactly 0.3 is needed
        $this->assertSame(3, $this->service->getMaximumPlannableCount($this->project));
        $this->assertSame(3, $this->service->getMaximumPlannableCountForBOMEntry($this->bomEntry));
        $this->assertTrue($this->service->isProjectPlannable($this->project, 3));
        $this->assertSame([], $this->service->getNonPlannableParts($this->project, 3));

        $plannedBuild = new PlannedBuild();
        $plannedBuild->setProject($this->project)->setNumberOfBuilds(3);
        $this->assertSame(0.3, $plannedBuild->getRequiredAmountForBOMEntry($this->bomEntry));

        //0.7 + 0.2 is not exactly 0.9 either, but covers it
        $this->bomEntry->setQuantity(0.3);
        $other_lot = new TestPlanningPartLot(532);
        $other_lot->setAmount(1.0);
        $this->part->addPartLot($other_lot);
        $this->reserve($plannedBuild, $this->bomEntry, $other_lot, 0.7);
        $this->reserve($plannedBuild, $this->bomEntry, $lot, 0.2);
        $this->assertSame(0.9, $plannedBuild->getReservedAmountForBOMEntry($this->bomEntry));
        $this->assertSame(0.9, $plannedBuild->getRequiredAmountForBOMEntry($this->bomEntry));
    }

    public function testNonPlannablePartsAddUpTheNeedsOfTheirBomEntries(): void
    {
        $this->bomEntry->setQuantity(2);
        $this->bomEntry->setName('R1');
        $other_entry = new ProjectBOMEntry();
        $other_entry->setPart($this->part);
        $other_entry->setQuantity(3);
        $other_entry->setName('R2');
        $this->project->addBomEntry($other_entry);
        $lot = new TestPlanningPartLot(541);
        $lot->setAmount(4);
        $this->part->addPartLot($lot);

        //Each entry on its own could be planned, but both together need 5 of the 4 pieces
        $this->assertFalse($this->service->isProjectPlannable($this->project));
        $non_plannable = $this->service->getNonPlannableParts($this->project);
        $this->assertCount(1, $non_plannable);
        $this->assertSame($this->part, $non_plannable[0]['part']);
        $this->assertEqualsWithDelta(5.0, $non_plannable[0]['needed'], PHP_FLOAT_EPSILON);
        $this->assertSame([$this->bomEntry, $other_entry], $non_plannable[0]['entries']);
        $this->assertSame([$this->bomEntry, $other_entry], $this->service->getNonPlannableProjectBomEntries($this->project));

        $lot->setAmount(5);
        $this->assertTrue($this->service->isProjectPlannable($this->project));
    }

    public function testPlansAllocatedBeforeGiveBackWhatTheyDoNotUseOfTheirReservations(): void
    {
        //Both plans reserved 3 pieces on the lot, but a stocktake reduced it to 4
        $lot = new TestPlanningPartLot(551);
        $lot->setAmount(4);
        $this->part->addPartLot($lot);
        $first = new PlannedBuild();
        $first->setProject($this->project)->setNumberOfBuilds(1);
        $this->reserve($first, $this->bomEntry, $lot, 3);
        $second = new PlannedBuild();
        $second->setProject($this->project)->setNumberOfBuilds(1);
        $this->reserve($second, $this->bomEntry, $lot, 3);

        //On its own, each plan only gets what the other one did not reserve
        $this->assertEqualsWithDelta(2.0, $this->service->getPlannedWithdrawals($second)[0]['remaining'], PHP_FLOAT_EPSILON);

        //Built one after another, the first plan takes 1 piece and leaves the remaining 3 to the second one
        $promised = [];
        $this->assertEqualsWithDelta(2.0, $this->service->getPlannedWithdrawals($first, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $this->service->getPlannedWithdrawals($second, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);

        //A plan that can take nothing gives back its whole reservation, but not more than the lot has
        $lot->setAmount(1);
        $promised = [];
        $this->assertEqualsWithDelta(3.0, $this->service->getPlannedWithdrawals($first, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(2.0, $this->service->getPlannedWithdrawals($second, null, $promised)[0]['remaining'], PHP_FLOAT_EPSILON);
    }
}
