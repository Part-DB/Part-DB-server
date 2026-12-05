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

namespace App\Helpers\Projects;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Validator\Constraints\ProjectSystem\ValidPlanProjectRequest;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Represents a request to reserve stock for a future build of a project (i.e. to create a PlannedBuild).
 * This is the planning-time analogue of ProjectBuildRequest: an unpersisted, per-request value object that
 * is validated and then handed to ProjectPlanningHelper::createPlan(). Unlike a build, planning never touches
 * stock levels directly (only reservations) and never adds to a builds part. Planning always succeeds: if
 * there is not enough available stock for a part, whatever is available gets reserved (partial reservation)
 * instead of blocking the plan from being created.
 *
 * The amounts to reserve are given per part lot. As a lot belongs to exactly one part, the BOM entries are grouped
 * by their part (see getPartGroups()): if multiple BOM entries use the same part, they share the lots of that part
 * and the amount reserved from a lot is distributed over these BOM entries when the plan is created.
 *
 * @see \App\Tests\Helpers\Projects\PlanProjectRequestTest
 */
#[ValidPlanProjectRequest]
final class PlanProjectRequest
{
    private const AMOUNT_PRECISION = 10;

    /**
     * The maximum number of builds that can be planned at once (it is stored in a 32 bit integer column).
     */
    public const MAX_NUMBER_OF_BUILDS = 1_000_000;

    private readonly int $number_of_builds;

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $name = '';

    private string $comment = '';

    /**
     * @var array<int, float> The amount to reserve, by part lot ID
     */
    private array $reservation_amounts = [];

    /**
     * @param  Project  $project  The project for which stock should be reserved
     * @param  int  $number_of_builds The number of builds that should be planned for
     * @param  (\Closure(PartLot): bool)|null  $canReserveFromLot Decides whether the user may reserve stock from a lot.
     *          Only these lots get a (non-zero) default reservation amount. Null means all lots are allowed.
     */
    public function __construct(private readonly Project $project, int $number_of_builds, ?\Closure $canReserveFromLot = null)
    {
        if ($number_of_builds < 1) {
            throw new \InvalidArgumentException('Number of builds must be at least 1!');
        }
        if ($number_of_builds > self::MAX_NUMBER_OF_BUILDS) {
            throw new \InvalidArgumentException('Number of builds must not be greater than ' . self::MAX_NUMBER_OF_BUILDS . '!');
        }
        $this->number_of_builds = $number_of_builds;

        $this->initializeArray($canReserveFromLot);
    }

    private function initializeArray(?\Closure $canReserveFromLot): void
    {
        $this->reservation_amounts = [];

        foreach ($this->getPartGroups() as $group) {
            $remaining_amount = $this->getNeededAmountForPart($group['part']);
            foreach ($this->getPartLotsForPart($group['part']) as $lot) {
                $id = $lot->getID() ?? throw new \RuntimeException("Part lot needs to have an ID!");

                if ($canReserveFromLot !== null && !$canReserveFromLot($lot)) {
                    $this->reservation_amounts[$id] = 0.0;
                    continue;
                }

                //An over-reserved lot (e.g. after a stocktake) has a negative available amount, so clamp it to zero
                $this->reservation_amounts[$id] = max(0.0, min($remaining_amount, $lot->getAvailableAmount()));
                $remaining_amount = round($remaining_amount - $this->reservation_amounts[$id], self::AMOUNT_PRECISION);
            }
        }
    }

    /**
     * Ensure that the projectBOMEntry belongs to the project, otherwise throw an exception.
     */
    private function ensureBOMEntryValid(ProjectBOMEntry $entry): void
    {
        if ($entry->getProject() !== $this->project) {
            throw new \InvalidArgumentException('The given BOM entry does not belong to the project!');
        }
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getNumberOfBuilds(): int
    {
        return $this->number_of_builds;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function setComment(string $comment): self
    {
        $this->comment = $comment;
        return $this;
    }

    /**
     * Returns the amount of parts that should be reserved from the given lot.
     */
    public function getLotReservationAmount(PartLot|int $lot): float
    {
        $lot_id = $lot instanceof PartLot ? $lot->getID() : $lot;

        if ($lot_id === null) {
            throw new \InvalidArgumentException('The given lot must have an ID!');
        }

        if (!array_key_exists($lot_id, $this->reservation_amounts)) {
            throw new \InvalidArgumentException('The given lot is not in the reservation amounts array!');
        }

        return $this->reservation_amounts[$lot_id];
    }

    /**
     * Sets the amount of parts that should be reserved from the given lot.
     * @return $this
     */
    public function setLotReservationAmount(PartLot|int $lot, float $amount): self
    {
        $lot_id = $lot instanceof PartLot ? $lot->getID() : $lot;

        if ($lot_id === null) {
            throw new \InvalidArgumentException('The given lot must have an ID!');
        }

        //Parts with whole-number quantities can only have whole-number reservations on each lot. Normalize it per
        //lot, as PartLot::getReservedAmount() rounds every lot separately (rounding only the sum would allow to
        //reserve more than the BOM entry needs).
        $part = $this->findPartOfLot($lot_id, $lot instanceof PartLot ? $lot : null);
        if ($part instanceof Part && !$part->useFloatAmount()) {
            $amount = round($amount);
        }

        $this->reservation_amounts[$lot_id] = $amount;

        return $this;
    }

    private function findPartOfLot(int $lot_id, ?PartLot $lot): ?Part
    {
        if ($lot instanceof PartLot) {
            return $lot->getPart();
        }

        foreach ($this->getPartGroups() as $group) {
            foreach ($this->getPartLotsForPart($group['part']) as $candidate) {
                if ($candidate->getID() === $lot_id) {
                    return $candidate->getPart();
                }
            }
        }

        return null;
    }

    /**
     * Returns the part BOM entries of the project grouped by their part, in the order of the BOM.
     * @return list<array{part: Part, entries: list<ProjectBOMEntry>}>
     */
    public function getPartGroups(): array
    {
        $groups = [];
        foreach ($this->getPartBomEntries() as $entry) {
            $part = $entry->getPart();
            if (!$part instanceof Part) {
                continue;
            }

            $key = spl_object_id($part);
            $groups[$key] ??= ['part' => $part, 'entries' => []];
            $groups[$key]['entries'][] = $entry;
        }

        return array_values($groups);
    }

    /**
     * Returns the BOM entries of the project which use the given part.
     * @return list<ProjectBOMEntry>
     */
    public function getBomEntriesForPart(Part $part): array
    {
        foreach ($this->getPartGroups() as $group) {
            if ($group['part'] === $part) {
                return $group['entries'];
            }
        }

        return [];
    }

    /**
     * Returns the sum of all reservation amounts for the given part (over all its lots).
     */
    public function getReservationAmountSumForPart(Part $part): float
    {
        $sum = 0.0;
        foreach ($this->getPartLotsForPart($part) as $lot) {
            $sum += $this->getLotReservationAmount($lot);
        }

        return round($sum, self::AMOUNT_PRECISION);
    }

    /**
     * Returns the lots of the given part, which stock can be reserved: lots with unknown stock or expired lots
     * can not be used for a build, so they are excluded.
     * @return PartLot[]
     */
    public function getPartLotsForPart(Part $part): array
    {
        return array_values($part->getPartLots()->filter(
            static fn (PartLot $lot): bool => !$lot->isInstockUnknown() && !($lot->isExpired() ?? false)
        )->toArray());
    }

    /**
     * Returns the available lots to reserve stock from for the given BOM entry (the lots of its part).
     * Please note that BOM entries using the same part share these lots, see getPartGroups().
     * @return PartLot[]|null Returns null if the entry is a non-part BOM entry
     */
    public function getPartLotsForBOMEntry(ProjectBOMEntry $projectBOMEntry): ?array
    {
        $this->ensureBOMEntryValid($projectBOMEntry);

        $part = $projectBOMEntry->getPart();
        if (!$part instanceof Part) {
            return null;
        }

        return $this->getPartLotsForPart($part);
    }

    /**
     * Returns the needed amount of parts for the given BOM entry, based on the number of planned builds.
     */
    public function getNeededAmountForBOMEntry(ProjectBOMEntry $entry): float
    {
        $this->ensureBOMEntryValid($entry);

        $amount = $entry->getQuantity() * $this->number_of_builds;

        if ($entry->getPart() instanceof Part && !$entry->getPart()->useFloatAmount()) {
            return round($amount);
        }

        return $amount;
    }

    /**
     * Returns the needed amount of the given part, summed over all BOM entries using it.
     */
    public function getNeededAmountForPart(Part $part): float
    {
        $sum = 0.0;
        foreach ($this->getBomEntriesForPart($part) as $entry) {
            $sum += $this->getNeededAmountForBOMEntry($entry);
        }

        return round($sum, self::AMOUNT_PRECISION);
    }

    /**
     * Distributes the amounts to reserve from the lots of the given part over the BOM entries using this part (in
     * the order of the BOM, each entry gets what it needs before the next one gets anything).
     * @return list<array{bomEntry: ProjectBOMEntry, lot: PartLot, amount: float}>
     */
    public function getReservationsForPart(Part $part): array
    {
        $entries = $this->getBomEntriesForPart($part);
        if ($entries === []) {
            return [];
        }

        $remaining_needs = array_map($this->getNeededAmountForBOMEntry(...), $entries);
        $last = count($entries) - 1;

        $result = [];
        $entry_index = 0;
        foreach ($this->getPartLotsForPart($part) as $lot) {
            $amount = $this->getLotReservationAmount($lot);
            while ($amount > 0) {
                //The validator ensures that not more than needed is reserved, anything left over goes to the last entry
                $take = $entry_index < $last ? min($amount, $remaining_needs[$entry_index]) : $amount;
                if ($take > 0) {
                    $result[] = ['bomEntry' => $entries[$entry_index], 'lot' => $lot, 'amount' => $take];
                    $remaining_needs[$entry_index] = round($remaining_needs[$entry_index] - $take, self::AMOUNT_PRECISION);
                    $amount = round($amount - $take, self::AMOUNT_PRECISION);
                }
                if ($amount > 0) {
                    $entry_index++;
                }
            }
        }

        return $result;
    }

    /**
     * Returns the list of all bom entries of the project.
     * @return ProjectBOMEntry[]
     */
    public function getBomEntries(): array
    {
        return $this->project->getBomEntries()->toArray();
    }

    /**
     * Returns all part-associated BOM entries of the project (only these need stock reservations).
     * @return ProjectBOMEntry[]
     */
    public function getPartBomEntries(): array
    {
        return $this->project->getBomEntries()->filter(fn (ProjectBOMEntry $entry) => $entry->isPartBomEntry())->toArray();
    }
}
