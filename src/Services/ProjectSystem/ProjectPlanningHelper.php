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
namespace App\Services\ProjectSystem;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Helpers\Projects\BuildPlannedBuildRequest;
use App\Helpers\Projects\PlanProjectRequest;
use App\Helpers\Projects\PlannedBuildPartRow;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Exceptions\PlanningStockConflictException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * This service handles the whole lifecycle of a PlannedBuild: creating a plan (reserving stock without
 * touching amounts), building it (consuming the reservation) and cancelling it (releasing the reservation).
 *
 * @see \App\Tests\Services\ProjectSystem\ProjectPlanningHelperTest
 */
final readonly class ProjectPlanningHelper
{
    /**
     * The precision amounts are rounded to, to get rid of floating point noise (same as ProjectBuildRequest).
     */
    private const AMOUNT_PRECISION = 10;

    public function __construct(
        private PartLotWithdrawAddHelper $withdrawAddHelper,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Returns the maximum number of times the given BOM entry could be planned for, based on the currently
     * available (i.e. not already reserved) stock of the used part.
     */
    public function getMaximumPlannableCountForBOMEntry(ProjectBOMEntry $projectBOMEntry): int
    {
        $part = $projectBOMEntry->getPart();

        if (!$part instanceof Part) {
            throw new \InvalidArgumentException('This function cannot determine the maximum plannable count for a BOM entry without a part!');
        }

        if ($projectBOMEntry->getQuantity() <= 0) {
            throw new \RuntimeException('The quantity of the BOM entry must be greater than 0!');
        }

        return (int) floor($part->getAvailableAmountSum() / $projectBOMEntry->getQuantity());
    }

    /**
     * Returns the needed quantity per build for every part used by the given project, summed over all BOM entries
     * that use the part (the same part can be used by multiple BOM entries).
     * @return list<array{part: Part, quantity: float, entries: list<ProjectBOMEntry>}>
     */
    private function getQuantitiesPerPart(Project $project): array
    {
        $result = [];
        foreach ($project->getBomEntries() as $bomEntry) {
            $part = $bomEntry->getPart();
            if (!$bomEntry->isPartBomEntry() || !$part instanceof Part) {
                continue;
            }

            $key = spl_object_id($part);
            $result[$key] ??= ['part' => $part, 'quantity' => 0.0, 'entries' => []];
            $result[$key]['quantity'] += $bomEntry->getQuantity();
            $result[$key]['entries'][] = $bomEntry;
        }

        return array_values($result);
    }

    /**
     * Returns the maximum number of times the given project could be planned for, based on the currently
     * available stock of the used parts in the BOM.
     */
    public function getMaximumPlannableCount(Project $project): int
    {
        $quantities = $this->getQuantitiesPerPart($project);
        if ($quantities === []) {
            return 0;
        }

        $maximum_plannable_count = PHP_INT_MAX;
        foreach ($quantities as ['part' => $part, 'quantity' => $quantity]) {
            if ($quantity <= 0) {
                throw new \RuntimeException('The quantity of the BOM entry must be greater than 0!');
            }
            $maximum_plannable_count = min($maximum_plannable_count, (int) floor(max(0.0, $part->getAvailableAmountSum()) / $quantity));
        }

        return $maximum_plannable_count;
    }

    public function isProjectPlannable(Project $project, int $number_of_builds = 1): bool
    {
        return $this->getMaximumPlannableCount($project) >= $number_of_builds;
    }

    /**
     * Returns the project BOM entries for which not enough available (non-reserved) stock exists for the
     * given number of planned builds. If multiple BOM entries use the same part, their needs are added up.
     * @return ProjectBOMEntry[]
     */
    public function getNonPlannableProjectBomEntries(Project $project, int $number_of_builds = 1): array
    {
        if ($number_of_builds < 1) {
            throw new \InvalidArgumentException('The number of builds must be greater than 0!');
        }

        $non_plannable_entries = [];
        foreach ($this->getQuantitiesPerPart($project) as ['part' => $part, 'quantity' => $quantity, 'entries' => $entries]) {
            if ($part->getAvailableAmountSum() < $quantity * $number_of_builds) {
                array_push($non_plannable_entries, ...$entries);
            }
        }

        return $non_plannable_entries;
    }

    /**
     * Returns whether the stock of the given lot can be used to build a plan: its amount must be known and it
     * must not be expired (mirrors Part::getAmountSum()).
     */
    private function isLotUsable(PartLot $lot): bool
    {
        return !$lot->isInstockUnknown() && !($lot->isExpired() ?? false);
    }

    /**
     * Returns the amount the given plan has reserved on the given lot (over all of its BOM entries).
     */
    private function getReservedAmountOnLot(PlannedBuild $plannedBuild, PartLot $lot): float
    {
        $sum = 0.0;
        foreach ($plannedBuild->getReservations() as $reservation) {
            if ($reservation->getPartLot() === $lot) {
                $sum += $reservation->getAmount();
            }
        }

        return $sum;
    }

    /**
     * Returns how much the given planned build can draw on from the given lot: what the plan has reserved on
     * it, plus whatever else is available (not reserved by some other plan). Never negative, as an over-reserved
     * lot (e.g. after a stocktake) simply has nothing to offer, but must not reduce what other lots provide.
     */
    private function getUsableAmountOnLot(PlannedBuild $plannedBuild, PartLot $lot): float
    {
        if (!$this->isLotUsable($lot)) {
            return 0.0;
        }

        return max(0.0, $lot->getAvailableAmount() + $this->getReservedAmountOnLot($plannedBuild, $lot));
    }

    /**
     * Returns how much of the given BOM entry's part is still missing to build the given planned build, even
     * counting stock that is available but not (yet) reserved by it. 0 if the entry can currently be provided
     * (or is not a part BOM entry). This uses the same allocation as building (see getPlannedWithdrawals()), so
     * stock is never counted twice for multiple BOM entries using the same part.
     * @param  (\Closure(PartLot): bool)|null  $canUseLot See getPlannedWithdrawals()
     */
    public function getShortfallForBomEntry(PlannedBuild $plannedBuild, ProjectBOMEntry $bomEntry, ?\Closure $canUseLot = null): float
    {
        foreach ($this->getPlannedWithdrawals($plannedBuild, $canUseLot) as $allocation) {
            if ($allocation['bomEntry'] === $bomEntry) {
                return $allocation['remaining'];
            }
        }

        return 0.0;
    }

    /**
     * Returns the BOM entries of the given planned build's source project that can not currently be built,
     * counting both what this plan already has reserved AND whatever stock is otherwise currently available.
     * An entry only ends up in the returned list if there really is not enough usable stock for it right now,
     * whether because there simply is not enough stock (or no stock lot at all), or because a lot's
     * physical stock was reduced below what is reserved on it since (e.g. via a stocktake) and nothing else made
     * up for it. Empty if the plan is currently buildable, or if its source project no longer exists.
     * @param  (\Closure(PartLot): bool)|null  $canUseLot See getPlannedWithdrawals()
     * @return ProjectBOMEntry[]
     */
    public function getMissingBomEntriesForPlan(PlannedBuild $plannedBuild, ?\Closure $canUseLot = null): array
    {
        $missing = [];
        foreach ($this->getPlannedWithdrawals($plannedBuild, $canUseLot) as $allocation) {
            if ($allocation['remaining'] > 0) {
                $missing[] = $allocation['bomEntry'];
            }
        }

        return $missing;
    }

    /**
     * Checks whether the given planned build can currently be built: its reservations plus whatever stock is
     * currently available (not reserved by some other plan) together cover everything its source project's BOM
     * needs for the planned number of builds. See getMissingBomEntriesForPlan().
     */
    public function isFullyReserved(PlannedBuild $plannedBuild, ?\Closure $canUseLot = null): bool
    {
        return [] === $this->getMissingBomEntriesForPlan($plannedBuild, $canUseLot);
    }

    /**
     * Returns the parts list of the given planned build: one row per part the plan needs, with the needed
     * amount and the amount reserved (while the plan is planned) or consumed (once it is built), including the
     * lots they come from. Also lists parts that have no stock lot (yet), so they are never hidden from the
     * list just because nothing could be reserved for them.
     * @param  string  $sortBy One of 'name', 'storage', 'needed', 'reserved', 'amount'
     * @return PlannedBuildPartRow[]
     */
    public function getPartRows(PlannedBuild $plannedBuild, string $sortBy = 'name', bool $ascending = true): array
    {
        if (PlannedBuildStatus::BUILT === $plannedBuild->getStatus() && null !== $plannedBuild->getBuiltParts()) {
            $rows = $this->getPartRowsFromBuiltSnapshot($plannedBuild);
        } else {
            $rows = $this->getPartRowsFromProject($plannedBuild);
        }

        $key = static fn (PlannedBuildPartRow $row): string|float => match ($sortBy) {
            'storage' => $row->getSortableStorageLocation(),
            'needed' => $row->needed,
            'reserved' => $row->reserved,
            'amount' => $row->stock ?? -1.0,
            default => $row->partName,
        };

        usort($rows, static function (PlannedBuildPartRow $a, PlannedBuildPartRow $b) use ($key, $ascending): int {
            $a_key = $key($a);
            $b_key = $key($b);

            $result = is_string($a_key) ? strnatcasecmp($a_key, (string) $b_key) : $a_key <=> $b_key;
            if (0 === $result) {
                //Keep the order deterministic for equal values
                $result = strnatcasecmp($a->partName, $b->partName);
            }

            return $ascending ? $result : -$result;
        });

        return $rows;
    }

    /**
     * @return PlannedBuildPartRow[]
     */
    private function getPartRowsFromProject(PlannedBuild $plannedBuild): array
    {
        $is_planned = PlannedBuildStatus::PLANNED === $plannedBuild->getStatus();

        //Normally we list the parts the source project needs. If it does not exist anymore, fall back to the
        //parts that something is reserved for.
        $bom_entries = [];
        $project = $plannedBuild->getProject();
        if ($project instanceof Project) {
            $bom_entries = $project->getBomEntries()->filter(static fn (ProjectBOMEntry $entry): bool => $entry->isPartBomEntry())->toArray();
        } else {
            foreach ($plannedBuild->getReservations() as $reservation) {
                $bom_entries[spl_object_id($reservation->getBomEntry())] = $reservation->getBomEntry();
            }
        }

        //Shortfalls of the entries, determined by the same allocation as building
        $shortfalls = new \SplObjectStorage();
        if ($is_planned) {
            foreach ($this->getPlannedWithdrawals($plannedBuild) as $allocation) {
                $shortfalls[$allocation['bomEntry']] = $allocation['remaining'];
            }
        }

        $rows = [];
        foreach ($bom_entries as $bomEntry) {
            $part = $bomEntry->getPart();
            if (!$part instanceof Part) {
                continue;
            }

            $lots = [];
            foreach ($plannedBuild->getReservations() as $reservation) {
                if ($reservation->getBomEntry() !== $bomEntry) {
                    continue;
                }
                $lot = $reservation->getPartLot();
                $lots[] = [
                    'name' => $lot->getName(),
                    'storage_location' => $lot->getStorageLocation(),
                    'storage_location_name' => $lot->getStorageLocation()?->getFullPath(),
                    'amount' => $reservation->getAmount(),
                    'over_committed' => $lot->getAvailableAmount() < 0,
                ];
            }

            $rows[] = new PlannedBuildPartRow(
                part: $part,
                partName: $part->getName(),
                bomEntryName: $bomEntry->getName(),
                mountnames: $bomEntry->getMountnames(),
                needed: $plannedBuild->getRequiredAmountForBOMEntry($bomEntry),
                reserved: $plannedBuild->getReservedAmountForBOMEntry($bomEntry),
                lots: $lots,
                stock: $part->getAmountSum(),
                missing: $is_planned && ($shortfalls[$bomEntry] ?? 0.0) > 0,
            );
        }

        return $rows;
    }

    /**
     * @return PlannedBuildPartRow[]
     */
    private function getPartRowsFromBuiltSnapshot(PlannedBuild $plannedBuild): array
    {
        $snapshot = $plannedBuild->getBuiltParts() ?? [];

        //The parts might have been deleted since, so look up which of them still exist (in a single query)
        $part_ids = array_values(array_filter(array_column($snapshot, 'part_id'), static fn (?int $id): bool => null !== $id));
        $parts = [];
        if ([] !== $part_ids) {
            foreach ($this->entityManager->getRepository(Part::class)->findBy(['id' => $part_ids]) as $part) {
                $parts[$part->getID()] = $part;
            }
        }

        $rows = [];
        foreach ($snapshot as $entry) {
            $part = isset($entry['part_id']) ? ($parts[$entry['part_id']] ?? null) : null;

            $lots = [];
            $consumed = 0.0;
            foreach ($entry['lots'] as $lot) {
                $consumed += $lot['amount'];
                $lots[] = [
                    'name' => $lot['name'],
                    'storage_location' => null,
                    'storage_location_name' => $lot['storage_location'],
                    'amount' => $lot['amount'],
                    'over_committed' => false,
                ];
            }

            $rows[] = new PlannedBuildPartRow(
                part: $part,
                partName: $entry['part_name'],
                bomEntryName: $entry['bom_entry_name'],
                mountnames: $entry['mountnames'],
                needed: $entry['needed'],
                reserved: $consumed,
                lots: $lots,
                stock: $part?->getAmountSum(),
                missing: false,
            );
        }

        return $rows;
    }

    /**
     * Creates a new PlannedBuild (and its PartLotReservations) from the given, already-validated request.
     * This does not flush changes to DB, you have to do this yourself. No stock amount is ever changed here -
     * only reservations are created.
     *
     * This does not protect against concurrent reservations of the same stock, use createAndSavePlan() for
     * persisting a plan from a web request.
     */
    public function createPlan(PlanProjectRequest $request): PlannedBuild
    {
        $plannedBuild = new PlannedBuild();
        //setName() is declared on AbstractNamedDBElement (returns self=AbstractNamedDBElement), so it can not
        //be chained together with PlannedBuild-specific setters without breaking static return typing.
        $plannedBuild->setName($request->getName());
        $plannedBuild->setProject($request->getProject())
            ->setComment($request->getComment())
            ->setNumberOfBuilds($request->getNumberOfBuilds())
            ->setStatus(PlannedBuildStatus::PLANNED);

        foreach ($request->getPartGroups() as $group) {
            //The amount reserved from a lot is distributed over the BOM entries using its part
            foreach ($request->getReservationsForPart($group['part']) as ['bomEntry' => $bomEntry, 'lot' => $lot, 'amount' => $amount]) {
                $reservation = new PartLotReservation($plannedBuild, $bomEntry, $lot, $amount);
                $plannedBuild->addReservation($reservation);
                $bomEntry->addReservation($reservation);
                $lot->addReservation($reservation);
                $this->entityManager->persist($reservation);
            }
        }

        $this->entityManager->persist($plannedBuild);

        return $plannedBuild;
    }

    /**
     * Creates the plan like createPlan() and saves it to the database, safe against concurrent requests: the
     * requested lots are locked (pessimistic write lock) inside a transaction and their availability is checked
     * against the current database state before anything is saved, so that two concurrent requests can not both
     * reserve the same stock. The caller is responsible for checking the permissions of the user for each lot.
     *
     * @throws PlanningStockConflictException If a lot does not have enough available stock anymore
     */
    public function createAndSavePlan(PlanProjectRequest $request): PlannedBuild
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->lockAndCheckAvailability($request);

            $plannedBuild = $this->createPlan($request);
            $this->entityManager->flush();
            $connection->commit();
        } catch (PlanningStockConflictException $e) {
            //Nothing was persisted yet, so the entity manager is still usable
            $connection->rollBack();
            throw $e;
        } catch (\Throwable $e) {
            $this->entityManager->close();
            $connection->rollBack();
            throw $e;
        }

        return $plannedBuild;
    }

    /**
     * Locks all lots the request wants to reserve from and verifies against the freshly loaded database state
     * (not the possibly outdated in-memory state) that they still have enough available stock.
     * @throws PlanningStockConflictException
     */
    private function lockAndCheckAvailability(PlanProjectRequest $request): void
    {
        /** @var array<int, array{lot: PartLot, amount: float}> $requested */
        $requested = [];
        foreach ($request->getPartGroups() as $group) {
            foreach ($request->getPartLotsForPart($group['part']) as $lot) {
                $amount = $request->getLotReservationAmount($lot);
                if ($amount > 0) {
                    $id = $lot->getID() ?? throw new \RuntimeException('Part lot needs to have an ID!');
                    $requested[$id] = ['lot' => $lot, 'amount' => $amount];
                }
            }
        }

        if ([] === $requested) {
            return;
        }

        $ids = array_keys($requested);

        //Lock (and reload) the lots. Concurrent plans for the same lots have to wait here, until we are done.
        $this->entityManager->createQueryBuilder()
            ->select('lot')
            ->from(PartLot::class, 'lot')
            ->where('lot.id IN (:ids)')
            //Lock in a fixed order (like PartLotWithdrawAddHelper::lockLots()), so concurrent requests can not deadlock
            ->orderBy('lot.id', 'ASC')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        //The reservations of other plans might have changed since the lots were loaded, so ask the DB directly
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(reservation.partLot) AS lot_id', 'SUM(reservation.amount) AS reserved')
            ->from(PartLotReservation::class, 'reservation')
            ->where('IDENTITY(reservation.partLot) IN (:ids)')
            ->groupBy('lot_id')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        $reserved = [];
        foreach ($rows as $row) {
            $reserved[(int) $row['lot_id']] = (float) $row['reserved'];
        }

        foreach ($requested as $id => ['lot' => $lot, 'amount' => $amount]) {
            $already_reserved = $reserved[$id] ?? 0.0;
            if ($lot->getPart() instanceof Part && !$lot->getPart()->useFloatAmount()) {
                $already_reserved = round($already_reserved);
            }

            if ($amount > $lot->getAmount() - $already_reserved + 1e-9) {
                throw new PlanningStockConflictException(sprintf('The part lot "%s" does not have enough available stock anymore!', $lot->getName()));
            }
        }
    }

    /**
     * Releases every reservation of the given planned build, updating all three in-memory collections
     * synchronously (no flush needed in between) so that PartLot::getAvailableAmount() reflects the release
     * immediately.
     */
    private function releaseAllReservations(PlannedBuild $plannedBuild): void
    {
        //Snapshot to an array first, as we mutate the live Collection while iterating.
        foreach ($plannedBuild->getReservations()->toArray() as $reservation) {
            $plannedBuild->removeReservation($reservation);
            $reservation->getBomEntry()->removeReservation($reservation);
            $reservation->getPartLot()->removeReservation($reservation);
            $this->entityManager->remove($reservation);
        }
    }

    /**
     * Cancels the given planned build: releases all its reservations (returning the reserved amounts back
     * to "available") and marks it as cancelled. No stock amount is ever changed. You have to flush changes
     * to DB afterward.
     */
    public function cancel(PlannedBuild $plannedBuild): void
    {
        if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
            throw new \RuntimeException('Only planned (not yet built or cancelled) planned builds can be cancelled!');
        }

        $this->releaseAllReservations($plannedBuild);
        $plannedBuild->setStatus(PlannedBuildStatus::CANCELLED);
    }

    /**
     * Determines from which lots the stock for the given plan would be taken if it was built right now. Nothing is
     * changed by this method. For every part BOM entry of the plan's source project (in BOM order):
     *  1. the stock this plan has reserved for the entry is used first (if the lot is still usable),
     *  2. any shortfall is then taken from the other usable lots of the part, in the order of the lots.
     * Lots with unknown or expired stock are never used. Stock assigned to one BOM entry is not available for
     * another one using the same part. The stock this plan has reserved counts as available for it.
     *
     * Use this to check the permissions of the user for the affected lots before building.
     *
     * @param  (\Closure(PartLot): bool)|null  $canUseLot Decides whether stock may be taken from a lot (e.g. whether
     *        the user may withdraw from it). Null allows all lots.
     * @return list<array{bomEntry: ProjectBOMEntry, part: Part, needed: float, remaining: float, lots: list<array{lot: PartLot, amount: float}>}>
     *         One element per part BOM entry. "remaining" is the amount that could not be provided from stock.
     */
    public function getPlannedWithdrawals(PlannedBuild $plannedBuild, ?\Closure $canUseLot = null): array
    {
        $project = $plannedBuild->getProject();
        if (!$project instanceof Project) {
            return [];
        }

        /** @var array<int, float> $taken Stock that was already assigned to an earlier BOM entry (the same part can be used by multiple entries) */
        $taken = [];

        $result = [];
        foreach ($project->getBomEntries() as $bomEntry) {
            $part = $bomEntry->getPart();
            if (!$bomEntry->isPartBomEntry() || !$part instanceof Part) {
                continue;
            }

            $needed = $plannedBuild->getRequiredAmountForBOMEntry($bomEntry);
            $remaining = $needed;
            /** @var array<int, PartLot> $used_lots */
            $used_lots = [];
            /** @var array<int, float> $amounts */
            $amounts = [];

            //The lots to take stock from, with the maximum amount to take from them:
            //1. What this plan has reserved for this entry (on lots of the part the entry currently uses),
            //2. any shortfall from the other usable stock of the part
            $candidates = [];
            foreach ($plannedBuild->getReservations() as $reservation) {
                if ($reservation->getBomEntry() === $bomEntry && $reservation->getPartLot()->getPart() === $part) {
                    $candidates[] = [$reservation->getPartLot(), $reservation->getAmount()];
                }
            }
            foreach ($part->getPartLots() as $lot) {
                $candidates[] = [$lot, PHP_FLOAT_MAX];
            }

            foreach ($candidates as [$lot, $max]) {
                if ($remaining <= 0) {
                    break;
                }

                if ($canUseLot !== null && !$canUseLot($lot)) {
                    continue;
                }

                $key = spl_object_id($lot);
                $usable_left = round($this->getUsableAmountOnLot($plannedBuild, $lot) - ($taken[$key] ?? 0.0), self::AMOUNT_PRECISION);
                $take = min($remaining, $max, $usable_left);
                if ($take <= 0) {
                    continue;
                }

                $taken[$key] = round(($taken[$key] ?? 0.0) + $take, self::AMOUNT_PRECISION);
                $amounts[$key] = round(($amounts[$key] ?? 0.0) + $take, self::AMOUNT_PRECISION);
                $used_lots[$key] = $lot;
                //Round at the stock precision, so that floating point noise (e.g. 0.8 - 0.7 - 0.1) does not count as missing
                $remaining = round($remaining - $take, self::AMOUNT_PRECISION);
            }

            $lots = [];
            foreach ($used_lots as $key => $lot) {
                $lots[] = ['lot' => $lot, 'amount' => $amounts[$key]];
            }

            $result[] = [
                'bomEntry' => $bomEntry,
                'part' => $part,
                'needed' => $needed,
                'remaining' => max(0.0, $remaining),
                'lots' => $lots,
            ];
        }

        return $result;
    }

    /**
     * Locks (and reloads) the given planned build, so that its status and reservations can not be changed by
     * concurrent requests until the running transaction ends. Building, cancelling and deleting a plan all lock
     * the plan first, so they can not run at the same time. Must be called inside a transaction, before anything
     * is changed, as unsaved changes of the plan are discarded.
     */
    public function lockPlan(PlannedBuild $plannedBuild): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('A planned build can only be locked inside a transaction!');
        }

        //This also resets the reservations collection, so it is loaded again from the database
        $this->entityManager->refresh($plannedBuild, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * Cancels the given planned build like cancel(), but safe against concurrent requests (e.g. building the same
     * plan at the same time): the plan is locked and reloaded inside a transaction, and the changes are flushed.
     * @return bool True if the plan was cancelled, false if it is not in the PLANNED status anymore (e.g. because it
     *              was built by another request in the meantime), in which case nothing was changed.
     */
    public function cancelLocked(PlannedBuild $plannedBuild): bool
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->lockPlan($plannedBuild);

            if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
                $connection->rollBack();

                return false;
            }

            $this->cancel($plannedBuild);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        return true;
    }

    /**
     * Deletes the given planned build, safe against concurrent requests (see cancelLocked()). A plan that is still
     * planned is cancelled first (releasing its reservations), so that no orphaned reservations are left behind.
     */
    public function deleteLocked(PlannedBuild $plannedBuild): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->lockPlan($plannedBuild);

            if (PlannedBuildStatus::PLANNED === $plannedBuild->getStatus()) {
                $this->cancel($plannedBuild);
            }

            $this->entityManager->remove($plannedBuild);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Locks (and reloads) the given planned build and all stock lots of the parts its source project uses, so that
     * neither its status nor the stock can be changed by concurrent requests (e.g. building the same plan twice, or
     * withdrawing the stock) until the running transaction ends. Must be called inside a transaction, before
     * anything is changed, as unsaved changes of these entities are discarded.
     */
    public function lockForBuild(PlannedBuild $plannedBuild): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('A planned build can only be locked inside a transaction!');
        }

        $this->lockPlan($plannedBuild);

        $lots = [];
        foreach ($plannedBuild->getProject()?->getBomEntries() ?? [] as $bomEntry) {
            foreach ($bomEntry->getPart()?->getPartLots() ?? [] as $lot) {
                $lots[] = $lot;
            }
        }
        foreach ($plannedBuild->getReservations() as $reservation) {
            $lots[] = $reservation->getPartLot();
        }

        $this->withdrawAddHelper->lockLots(...$lots);
    }

    /**
     * Builds the given planned build (via its BuildPlannedBuildRequest): withdraws the full amount its
     * source project's BOM needs for the planned number of builds and marks the plan as BUILT. The plan is kept
     * (it is not deleted) as a record of who planned and built it and what was consumed: the lots actually used
     * are stored on the plan as a snapshot, see PlannedBuild::getBuiltParts(). Optionally also adds the
     * finished builds to the project's builds part. You have to flush changes to DB afterward.
     *
     * The withdrawal is re-derived from current stock rather than simply consuming the plan's existing
     * reservations as-is. This is what allows a plan that was only partially reserved at planning time (not
     * enough available stock back then, or no stock lot at all) to still be built once the part has since been
     * restocked - see getPlannedWithdrawals() for the matching allocation. The plan's reservations are released
     * after the allocation was determined: PartLot::getAvailableAmount() is computed from the in-memory
     * reservations collection, so releasing before withdrawing makes the freed amount withdrawable - otherwise
     * the very stock that was reserved for this plan would be rejected. The caller is responsible for checking
     * the permissions of the user for the lots returned by getPlannedWithdrawals().
     *
     * @param  (\Closure(PartLot): bool)|null  $canUseLot See getPlannedWithdrawals()
     * @throws \RuntimeException if the plan is not in the PLANNED status, or if it can not currently be built
     *                           (see getMissingBomEntriesForPlan()) - building a plan that falls short would
     *                           silently produce fewer completed units than requested, so it is refused
     *                           outright instead.
     */
    public function doBuild(BuildPlannedBuildRequest $buildRequest, ?\Closure $canUseLot = null): void
    {
        $plannedBuild = $buildRequest->getPlannedBuild();

        if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
            throw new \RuntimeException('Only planned (not yet built or cancelled) planned builds can be built!');
        }

        $allocations = $this->getPlannedWithdrawals($plannedBuild, $canUseLot);
        foreach ($allocations as $allocation) {
            if ($allocation['remaining'] > 0) {
                throw new \RuntimeException('This planned build does not have enough parts reserved or available to cover its full bill of materials and can not be built yet!');
            }
        }

        $message = $buildRequest->getComment() . ' (Planned build: ' . $plannedBuild->getName() . ')';

        $this->releaseAllReservations($plannedBuild);

        $built_parts = [];
        foreach ($allocations as $allocation) {
            $bomEntry = $allocation['bomEntry'];
            $part = $allocation['part'];

            foreach ($allocation['lots'] as $used) {
                $this->withdrawAddHelper->withdraw($used['lot'], $used['amount'], $message);
            }

            $built_parts[] = [
                'part_id' => $part->getID(),
                'part_name' => $part->getName(),
                'bom_entry_name' => $bomEntry->getName(),
                'mountnames' => $bomEntry->getMountnames(),
                'needed' => $allocation['needed'],
                'lots' => array_map(static fn (array $used): array => [
                    'name' => $used['lot']->getName(),
                    'storage_location' => $used['lot']->getStorageLocation()?->getFullPath(),
                    'amount' => $used['amount'],
                ], $allocation['lots']),
            ];
        }

        if ($buildRequest->getAddBuildsToBuildsPart() && $buildRequest->getBuildsPartLot() instanceof PartLot) {
            $this->withdrawAddHelper->add($buildRequest->getBuildsPartLot(), $plannedBuild->getNumberOfBuilds(), $message);
        }

        $plannedBuild->setBuiltParts($built_parts);
        $plannedBuild->setStatus(PlannedBuildStatus::BUILT);
    }
}
