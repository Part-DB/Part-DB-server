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
use App\Validator\Constraints\ProjectSystem\ValidProjectBuildRequest;

/**
 * @see \App\Tests\Helpers\Projects\ProjectBuildRequestTest
 */
#[ValidProjectBuildRequest]
final class ProjectBuildRequest
{
    private readonly int $number_of_builds;

    /**
     * @var array<int, float>
     */
    private array $withdraw_amounts = [];

    private string $comment = '';

    private ?PartLot $builds_lot = null;

    private bool $add_build_to_builds_part = false;

    private bool $dont_check_quantity = false;

    /**
     * The number of decimal places to which calculated amounts are rounded, to get rid of floating point inaccuracies
     * (e.g. 0.26 * 11 = 2.8600000000000003), which would otherwise make the build form impossible to submit.
     */
    private const AMOUNT_PRECISION = 10;

    /**
     * @param  Project  $project  The project that should be build
     * @param  int  $number_of_builds The number of builds that should be created
     */
    public function __construct(private readonly Project $project, int $number_of_builds)
    {
        if ($number_of_builds < 1) {
            throw new \InvalidArgumentException('Number of builds must be at least 1!');
        }
        $this->number_of_builds = $number_of_builds;

        $this->initializeArray();

        //By default, use the first lot of the builds part, that the builds can be added to, if there is one.
        if($project->getBuildPart() instanceof Part) {
            $this->add_build_to_builds_part = true;
            foreach( $project->getBuildPart()->getPartLots() as $lot) {
                if (!$lot->isInstockUnknown() && !($lot->getStorageLocation()?->isFull() ?? false)) {
                    $this->builds_lot = $lot;
                    break;
                }
            }
        }
    }

    private function initializeArray(): void
    {
        //Completely reset the array
        $this->withdraw_amounts = [];

        //Now create an array for each BOM entry
        foreach ($this->getPartGroups() as $group) {
            $remaining_amount = $this->getNeededAmountForPart($group['part']);
            foreach($this->getPartLotsForBOMEntry($group['entries'][0]) as $lot) {
                //If the lot has instock use it for the build
                $id = $lot->getID() ?? throw new \RuntimeException("Part lot needs to have an ID!");

                $this->withdraw_amounts[$id] = min($remaining_amount, $lot->getWithdrawableAmount());
                $remaining_amount = round($remaining_amount - max(0, $this->withdraw_amounts[$id]), self::AMOUNT_PRECISION);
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

    /**
     * Returns the partlot where the builds should be added to, or null if it should not be added to any lot.
     */
    public function getBuildsPartLot(): ?PartLot
    {
        return $this->builds_lot;
    }

    /**
     * Return if the builds should be added to the builds part of this project as new stock
     */
    public function getAddBuildsToBuildsPart(): bool
    {
        return $this->add_build_to_builds_part;
    }

    /**
     * Set if the builds should be added to the builds part of this project as new stock
     * @return $this
     */
    public function setAddBuildsToBuildsPart(bool $new_value): self
    {
        $this->add_build_to_builds_part = $new_value;

        if ($new_value === false) {
            $this->builds_lot = null;
        }

        return $this;
    }

    /**
     * Set the partlot where the builds should be added to, or null if it should not be added to any lot.
     * The part lot must belong to the project build part, or an exception is thrown!
     * @return $this
     */
    public function setBuildsPartLot(?PartLot $new_part_lot): self
    {
        //Ensure that this new_part_lot belongs to the project
        if (($new_part_lot instanceof PartLot && $new_part_lot->getPart() !== $this->project->getBuildPart()) || !$this->project->getBuildPart() instanceof Part) {
            throw new \InvalidArgumentException('The given part lot does not belong to the projects build part!');
        }

        if ($new_part_lot instanceof PartLot) {
            $this->setAddBuildsToBuildsPart(true);
        }

        $this->builds_lot = $new_part_lot;

        return $this;
    }

    /**
     * Returns the comment where the user can write additional information about the build.
     */
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * Sets the comment where the user can write additional information about the build.
     */
    public function setComment(string $comment): void
    {
        $this->comment = $comment;
    }

    /**
     * Returns the amount of parts that should be withdrawn from the given lot for the corresponding BOM entry.
     * @param PartLot|int $lot The part lot (or the ID of the part lot) for which the withdrawal amount should be got
     */
    public function getLotWithdrawAmount(PartLot|int $lot): float
    {
        $lot_id = $lot instanceof PartLot ? $lot->getID() : $lot;

        if ($lot_id === null) {
            throw new \InvalidArgumentException('The given lot must have an ID!');
        }

        if (! array_key_exists($lot_id, $this->withdraw_amounts)) {
            throw new \InvalidArgumentException('The given lot is not in the withdraw amounts array!');
        }

        return $this->withdraw_amounts[$lot_id];
    }

    /**
     * Sets the amount of parts that should be withdrawn from the given lot for the corresponding BOM entry.
     * @param PartLot|int $lot The part lot (or the ID of the part lot) for which the withdrawal amount should be got
     * @return $this
     */
    public function setLotWithdrawAmount(PartLot|int $lot, float $amount): self
    {
        if ($lot instanceof PartLot) {
            $lot_id = $lot->getID();
        } else {
            $lot_id = $lot;
        }

        if ($lot_id === null) {
            throw new \InvalidArgumentException('The given lot must have an ID!');
        }

        $this->withdraw_amounts[$lot_id] = $amount;

        return $this;
    }

    /**
     * Returns the sum of all withdraw amounts for the given BOM entry.
     */
    public function getWithdrawAmountSum(ProjectBOMEntry $entry): float
    {
        $this->ensureBOMEntryValid($entry);

        $sum = 0;
        foreach ($this->getPartLotsForBOMEntry($entry) as $lot) {
            $sum += $this->getLotWithdrawAmount($lot);
        }

        if ($entry->getPart() && !$entry->getPart()->useFloatAmount()) {
            return round($sum);
        }

        return round($sum, self::AMOUNT_PRECISION);
    }

    /**
     * Returns the number of available lots to take stock from for the given BOM entry.
     * @return PartLot[]|null Returns null if the entry is a non-part BOM entry
     */
    public function getPartLotsForBOMEntry(ProjectBOMEntry $projectBOMEntry): ?array
    {
        $this->ensureBOMEntryValid($projectBOMEntry);

        if (!$projectBOMEntry->getPart() instanceof Part) {
            return null;
        }

        //Filter out all lots which have unknown instock
        return $projectBOMEntry->getPart()->getPartLots()->filter(fn (PartLot $lot) => !$lot->isInstockUnknown())->toArray();
    }

    /**
     * Returns the needed amount of parts for the given BOM entry.
     */
    public function getNeededAmountForBOMEntry(ProjectBOMEntry $entry): float
    {
        $this->ensureBOMEntryValid($entry);

        return round($entry->getQuantity() * $this->number_of_builds, self::AMOUNT_PRECISION);
    }

    /**
     * Returns the list of all bom entries that have to be built.
     * @return ProjectBOMEntry[]
     */
    public function getBomEntries(): array
    {
        return $this->project->getBomEntries()->toArray();
    }

    /**
     * Returns the all part bom entries that have to be built.
     * @return ProjectBOMEntry[]
     */
    public function getPartBomEntries(): array
    {
        return $this->project->getBomEntries()->filter(fn(ProjectBOMEntry $entry) => $entry->isPartBomEntry())->toArray();
    }

    /**
     * Returns which project should be build
     */
    public function getProject(): Project
    {
        return $this->project;
    }

    /**
     * Returns the part BOM entries of the project grouped by their part, in the order of the BOM.
     * BOM entries using the same part share the lots of that part, so every lot has only one withdraw amount for all of them.
     * @return list<array{part: Part, entries: non-empty-list<ProjectBOMEntry>}>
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
     * Returns how many pieces of the given part are needed for all BOM entries using it.
     */
    public function getNeededAmountForPart(Part $part): float
    {
        $needed = 0.0;
        foreach ($this->getPartBomEntries() as $entry) {
            if ($entry->getPart() === $part) {
                $needed += $this->getNeededAmountForBOMEntry($entry);
            }
        }

        return round($needed, self::AMOUNT_PRECISION);
    }

    /**
     * Returns all lots with known stock, whose parts are used by the BOM. Every lot is only returned once.
     * @return list<PartLot>
     */
    public function getUsedLots(): array
    {
        $lots = [];
        foreach ($this->getPartGroups() as $group) {
            $lots[] = array_values($this->getPartLotsForBOMEntry($group['entries'][0]) ?? []);
        }

        return array_merge(...$lots);
    }

    /**
     * Returns the number of builds that should be created.
     */
    public function getNumberOfBuilds(): int
    {
        return $this->number_of_builds;
    }

    /**
     * If Set to true, the given withdraw amounts are used without any checks for requirements.
     * @return bool
     */
    public function isDontCheckQuantity(): bool
    {
        return $this->dont_check_quantity;
    }

    /**
     * Set to true, the given withdraw amounts are used without any checks for requirements.
     * @param  bool  $dont_check_quantity
     * @return $this
     */
    public function setDontCheckQuantity(bool $dont_check_quantity): self
    {
        $this->dont_check_quantity = $dont_check_quantity;
        return $this;
    }


}
