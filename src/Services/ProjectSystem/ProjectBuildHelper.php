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
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\PriceInformations\Currency;
use App\Exceptions\StockConflictException;
use App\Helpers\Projects\ProjectBuildRequest;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\Parts\PricedetailHelper;
use App\Helpers\AmountHelper;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @see \App\Tests\Services\ProjectSystem\ProjectBuildHelperTest
 */
final readonly class ProjectBuildHelper
{
    public function __construct(
        private PartLotWithdrawAddHelper $withdraw_add_helper,
        private PricedetailHelper $pricedetailHelper,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Returns the quantity of each part that is needed to build the given project once. Multiple BOM entries can use the
     * same part and share its stock, so their quantities are summed up.
     * @return array<int, float> The needed quantities, with the object ID of the part as key
     */
    private function getQuantityPerPart(Project $project): array
    {
        $quantities = [];
        foreach ($project->getBomEntries() as $bom_entry) {
            $part = $bom_entry->getPart();
            if ($part instanceof Part) {
                $key = spl_object_id($part);
                $quantities[$key] = AmountHelper::round(($quantities[$key] ?? 0.0) + $bom_entry->getQuantity());
            }
        }

        return $quantities;
    }

    /**
     * Returns how often the given quantity of the part can be taken from its available stock.
     */
    private function getBuildableCountForQuantity(Part $part, float $quantity): int
    {
        if ($quantity <= 0) {
            throw new \RuntimeException('The quantity of the BOM entry must be greater than 0!');
        }

        return (int) floor(AmountHelper::round($part->getAvailableAmountSum() / $quantity));
    }

    /**
     * Returns the maximum buildable amount of the given BOM entry based on the stock of the used parts.
     * If other BOM entries of the project use the same part, their quantities are taken into account too.
     * This function only works for BOM entries that are associated with a part.
     */
    public function getMaximumBuildableCountForBOMEntry(ProjectBOMEntry $projectBOMEntry): int
    {
        $part = $projectBOMEntry->getPart();

        if (!$part instanceof Part) {
            throw new \InvalidArgumentException('This function cannot determine the maximum buildable count for a BOM entry without a part!');
        }

        if ($projectBOMEntry->getQuantity() <= 0) {
            throw new \RuntimeException('The quantity of the BOM entry must be greater than 0!');
        }

        $project = $projectBOMEntry->getProject();
        $quantity = $project instanceof Project ? ($this->getQuantityPerPart($project)[spl_object_id($part)] ?? null) : null;

        return $this->getBuildableCountForQuantity($part, $quantity ?? $projectBOMEntry->getQuantity());
    }

    /**
     * Returns the maximum buildable amount of the given project, based on the stock of the used parts in the BOM.
     */
    public function getMaximumBuildableCount(Project $project): int
    {
        $bom_entries = $project->getBomEntries();
        if ($bom_entries->isEmpty()) {
            return 0;
        }
        $maximum_buildable_count = PHP_INT_MAX;
        $quantities = $this->getQuantityPerPart($project);
        foreach ($bom_entries as $bom_entry) {
            $part = $bom_entry->getPart();
            //Skip BOM entries without a part (as we can not determine that)
            if (!$part instanceof Part) {
                continue;
            }
            //The maximum buildable count for the whole project is the minimum of all BOM entries
            $maximum_buildable_count = min($maximum_buildable_count,
                $this->getBuildableCountForQuantity($part, $quantities[spl_object_id($part)]));
        }
        return $maximum_buildable_count;
    }

    /**
     * Returns the maximum buildable amount of the given project as string, based on the stock of the used parts in the BOM.
     * If the maximum buildable count is infinite, the string '∞' is returned.
     * @param  Project  $project
     * @return string
     */
    public function getMaximumBuildableCountAsString(Project $project): string
    {
        $max_count = $this->getMaximumBuildableCount($project);
        if ($max_count === PHP_INT_MAX) {
            return '∞';
        }
        return (string) $max_count;
    }

    /**
     * Checks if the given project can be built with the current stock.
     * This means that the maximum buildable count is greater or equal than the requested $number_of_projects
     * @param int $number_of_builds
     */
    public function isProjectBuildable(Project $project, int $number_of_builds = 1): bool
    {
        return $this->getMaximumBuildableCount($project) >= $number_of_builds;
    }

    /**
     * Check if the given BOM entry can be built with the current stock.
     * This means that the maximum buildable count is greater or equal than the requested $number_of_projects
     */
    public function isBOMEntryBuildable(ProjectBOMEntry $bom_entry, int $number_of_builds = 1): bool
    {
        return $this->getMaximumBuildableCountForBOMEntry($bom_entry) >= $number_of_builds;
    }

    /**
     * Returns the project BOM entries for which parts are missing in the stock for the given number of builds
     * @param  Project  $project The project for which the BOM entries should be checked
     * @param  int  $number_of_builds How often should the project be build?
     * @return ProjectBOMEntry[]
     */
    public function getNonBuildableProjectBomEntries(Project $project, int $number_of_builds = 1): array
    {
        if ($number_of_builds < 1) {
            throw new \InvalidArgumentException('The number of builds must be greater than 0!');
        }

        $non_buildable_entries = [];
        $quantities = $this->getQuantityPerPart($project);

        foreach ($project->getBomEntries() as $bomEntry) {
            $part = $bomEntry->getPart();

            //Skip BOM entries without a part (as we can not determine that)
            if (!$part instanceof Part) {
                continue;
            }

            $amount_sum = $part->getAvailableAmountSum();

            if ($amount_sum < AmountHelper::round($quantities[spl_object_id($part)] * $number_of_builds)) {
                $non_buildable_entries[] = $bomEntry;
            }
        }

        return $non_buildable_entries;
    }

    /**
     * Withdraw the parts from the stock using the given ProjectBuildRequest and create the build parts entries, if needed.
     * The ProjectBuildRequest has to be validated before!!
     * You have to flush changes to DB afterward
     */
    public function doBuild(ProjectBuildRequest $buildRequest): void
    {
        $message = $buildRequest->getComment();
        $message .= ' (Project build: '.$buildRequest->getProject()->getName().')';

        foreach ($buildRequest->getUsedLots() as $part_lot) {
            $amount = $buildRequest->getLotWithdrawAmount($part_lot);
            //An amount that is rounded to zero (for parts counted in whole pieces) does not change the stock
            if (!$part_lot->getPart()->useFloatAmount()) {
                $amount = round($amount);
            }
            if ($amount > 0) {
                $this->withdraw_add_helper->withdraw($part_lot, $amount, $message);
            }
        }

        if ($buildRequest->getAddBuildsToBuildsPart()) {
            $this->withdraw_add_helper->add($buildRequest->getBuildsPartLot(), $buildRequest->getNumberOfBuilds(), $message);
        }
    }

    /**
     * Builds the project like doBuild() and saves the result to the database, safe against concurrent requests: the
     * used lots (and the lot the builds are added to) are locked and reloaded inside a transaction, so that stock that
     * was reserved for a planned build in the meantime can not be taken, and concurrent builds can not both add to
     * the same old amount. The availability is checked again while withdrawing. If the build is refused, nothing is
     * saved. The ProjectBuildRequest has to be validated before, and the caller is responsible for checking the
     * permissions of the user for each stock operation.
     *
     * @return string|null Null if the build was saved, otherwise the translation key of the reason it was refused
     * @throws StockConflictException If the stock was changed in the meantime, so that it is not enough anymore
     */
    public function doBuildAndSave(ProjectBuildRequest $buildRequest): ?string
    {
        $lots = array_values(array_filter($buildRequest->getUsedLots(),
            static fn (PartLot $lot): bool => $buildRequest->getLotWithdrawAmount($lot) > 0));
        //A newly created lot (without ID) is skipped by lockLots()
        $buildsPartLot = $buildRequest->getBuildsPartLot();
        if ($buildRequest->getAddBuildsToBuildsPart() && $buildsPartLot instanceof PartLot) {
            $lots[] = $buildsPartLot;
        }

        $planned_lot_ids = array_map(static fn (PartLot $lot): ?int => $lot->getID(), array_filter($lots, static fn (PartLot $lot): bool => $lot !== $buildsPartLot));

        return $this->withdraw_add_helper->tryWithLockedLots($lots, function () use ($buildRequest, $buildsPartLot, $planned_lot_ids): ?string {
            //Locking reloads the lots. A lot whose stock became unknown in the meantime is not used by the build request
            //anymore, so its withdrawal would be skipped silently, although the build is reported as successful.
            $current_lot_ids = array_map(static fn (PartLot $lot): ?int => $lot->getID(), $buildRequest->getUsedLots());
            if (array_diff($planned_lot_ids, $current_lot_ids) !== []) {
                throw new StockConflictException('The stock of a used part lot was changed in the meantime, so that it can not be used for the build anymore!');
            }

            if ($buildRequest->getAddBuildsToBuildsPart() && $buildsPartLot instanceof PartLot && $buildsPartLot->getID() !== null) {
                //The lot was reloaded by locking it, so it could have been moved to another part in the meantime
                if ($buildsPartLot->getPart() !== $buildRequest->getProject()->getBuildPart()) {
                    throw new StockConflictException('The builds part lot was moved to another part in the meantime!');
                }
                //Adding the builds would fail (e.g. its storage location is full), so refuse before withdrawing anything
                if (!$this->withdraw_add_helper->canAdd($buildsPartLot)) {
                    return 'project.build.flash.builds_lot_not_addable';
                }
            }

            //Flush already here, so that a newly created builds part lot gets an ID and can be logged
            $this->entityManager->flush();
            $this->doBuild($buildRequest);

            return null;
        });
    }

    /**
     * Calculates the total price to build the given project N times, taking bulk pricing into account.
     * Returns null if no BOM entry has any pricing information.
     */
    public function calculateTotalBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateTotalBuildPriceRecursive($project, $number_of_builds, $currency, []);
    }

    /**
     * @param  Project[]  $parent_projects The projects whose price is currently calculated, and which use the given
     *                                     project as sub project. Needed to detect projects using each other.
     */
    private function calculateTotalBuildPriceRecursive(Project $project, int $number_of_builds, ?Currency $currency, array $parent_projects): ?BigDecimal
    {
        $parent_projects[] = $project;

        $total = BigDecimal::zero();
        $has_price = false;

        foreach ($project->getBomEntries() as $entry) {
            $sub_project = $entry->getPart()?->getBuiltProject();
            if ($sub_project instanceof Project) {
                //Do not multiply the unit price here, as it is rounded
                $price = $this->getSubProjectPrice($sub_project, $entry->getQuantity() * $number_of_builds, $currency, $parent_projects);
                if ($price !== null) {
                    $has_price = true;
                    $total = $total->plus($price);
                }
                continue;
            }

            $unit_price = $this->getBomEntryUnitPrice($entry, $number_of_builds, $currency);
            if ($unit_price === null) {
                continue;
            }
            $has_price = true;
            $total = $total->plus($unit_price->multipliedBy(BigDecimal::fromFloatShortest($entry->getQuantity()))->multipliedBy($number_of_builds));
        }

        return $has_price ? $total : null;
    }

    /**
     * Calculates the price of the given amount of builds of a sub project. All of them are built together, so the bulk
     * prices for the whole amount apply.
     *
     * @param  Project[]  $parent_projects
     */
    private function getSubProjectPrice(Project $sub_project, float $amount, ?Currency $currency, array $parent_projects): ?BigDecimal
    {
        //If the sub project (indirectly) contains itself, its price can not be determined
        if (in_array($sub_project, $parent_projects, true)) {
            return null;
        }

        //Only whole projects can be built, but only the used share of them is part of the price
        $amount = AmountHelper::round($amount);
        $builds = max(1, (int) ceil($amount));
        $total = $this->calculateTotalBuildPriceRecursive($sub_project, $builds, $currency, $parent_projects);
        if ($total === null || $amount === (float) $builds) {
            return $total;
        }

        return $total->multipliedBy(BigDecimal::fromFloatShortest($amount))->dividedBy($builds, 10, RoundingMode::HalfUp);
    }

    /**
     * Calculates the price to build one unit of the given project when ordering for N builds in total.
     * Returns null if no BOM entry has any pricing information.
     */
    public function calculateUnitBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        $total = $this->calculateTotalBuildPrice($project, $number_of_builds, $currency);
        if ($total === null) {
            return null;
        }
        return $total->dividedBy($number_of_builds, 10, RoundingMode::HalfUp);
    }

    /**
     * Returns the total build price rounded up to 2 decimal places, ready for display.
     */
    public function roundedTotalBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateTotalBuildPrice($project, $number_of_builds, $currency)
            ?->toScale(2, RoundingMode::Up);
    }

    /**
     * Returns the unit build price rounded up to 2 decimal places, ready for display.
     */
    public function roundedUnitBuildPrice(Project $project, int $number_of_builds = 1, ?Currency $currency = null): ?BigDecimal
    {
        return $this->calculateUnitBuildPrice($project, $number_of_builds, $currency)
            ?->toScale(2, RoundingMode::Up);
    }

    /**
     * Returns the effective unit price for a single piece of the given BOM entry,
     * taking bulk pricing and minimum order amounts into account for N builds.
     * Returns BigDecimal::zero() when no pricing data is available.
     */
    public function getEntryUnitPrice(ProjectBOMEntry $entry, int $number_of_builds = 1, ?Currency $currency = null): BigDecimal
    {
        return $this->getBomEntryUnitPrice($entry, $number_of_builds, $currency) ?? BigDecimal::zero();
    }

    /**
     * Returns the effective unit price for a single piece of the given BOM entry,
     * taking bulk pricing into account for N builds. The price is returned in the given currency (null for the base
     * currency).
     */
    private function getBomEntryUnitPrice(ProjectBOMEntry $entry, int $number_of_builds, ?Currency $currency): ?BigDecimal
    {
        $built_project = $entry->getPart()?->getBuiltProject();
        if ($built_project instanceof Project) {
            $amount = $entry->getQuantity() * $number_of_builds;
            if ($amount <= 0) {
                $amount = 1;
            }

            return $this->getSubProjectPrice($built_project, $amount, $currency, [])
                ?->dividedBy(BigDecimal::fromFloatShortest($amount), 10, RoundingMode::HalfUp);
        }

        if ($entry->getPart() instanceof Part) {
            $total_qty = $entry->getQuantity() * $number_of_builds;
            $min_order = $this->pricedetailHelper->getMinOrderAmount($entry->getPart());
            $effective_qty = ($min_order !== null) ? max($total_qty, $min_order) : $total_qty;
            return $this->pricedetailHelper->calculateAvgPrice($entry->getPart(), $effective_qty, $currency);
        }
        $price = $entry->getPrice();
        if ($price === null) {
            return null;
        }

        return $this->pricedetailHelper->convertMoneyToCurrency($price, $entry->getPriceCurrency(), $currency);
    }
}
