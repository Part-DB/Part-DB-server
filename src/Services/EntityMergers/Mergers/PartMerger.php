<?php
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

declare(strict_types=1);


namespace App\Services\EntityMergers\Mergers;

use App\Entity\Parts\InfoProviderReference;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartAssociation;
use App\Entity\PriceInformations\Orderdetail;

/**
 * This class merges two parts together.
 *
 * @implements EntityMergerInterface<Part>
 * @see \App\Tests\Services\EntityMergers\Mergers\PartMergerTest
 */
class PartMerger implements EntityMergerInterface
{

    use EntityMergerHelperTrait;

    public function supports(object $target, object $other, array $context = []): bool
    {
        return $target instanceof Part && $other instanceof Part;
    }

    public function merge(object $target, object $other, array $context = []): Part
    {
        if (!$target instanceof Part || !$other instanceof Part) {
            throw new \InvalidArgumentException('The target and the other entity must be instances of Part');
        }
        if ($target === $other) {
            throw new \InvalidArgumentException('A part can not be merged with itself!');
        }

        //Merge basic fields
        $this->mergeTextWithSeparator($target, $other, 'name');
        $this->mergeTextWithSeparator($target, $other, 'description');
        $this->mergeComment($target, $other);
        $this->useOtherValueIfNotEmtpy($target, $other, 'manufacturer_product_url');
        $this->useOtherValueIfNotEmtpy($target, $other, 'manufacturer_product_number');
        $this->useOtherValueIfNotEmtpy($target, $other, 'mass');
        $this->useOtherValueIfNotEmtpy($target, $other, 'ipn');
        $this->useOtherValueIfNotEmtpy($target, $other, 'gtin');

        //Merge relations to other entities
        $this->useOtherValueIfNotNull($target, $other, 'manufacturer');
        $this->useOtherValueIfNotNull($target, $other, 'footprint');
        $this->useOtherValueIfNotNull($target, $other, 'category');
        $this->useOtherValueIfNotNull($target, $other, 'partUnit');
        $this->useOtherValueIfNotNull($target, $other, 'partCustomState');

        //We assume that the higher value is the correct one for minimum instock
        $this->useLargerValue($target, $other, 'minamount');

        //We assume that a part needs review and is a favorite if one of the parts is
        $this->useTrueValue($target, $other, 'needs_review');
        $this->useTrueValue($target, $other, 'favorite');

        //Merge the tags using the tag merger
        $this->mergeTags($target, $other, 'tags');

        //Merge manufacturing status
        $this->useCallback(function (?ManufacturingStatus $t, ?ManufacturingStatus $o): ManufacturingStatus {
            //Use the other value, if the target value is not set
            if ($t === ManufacturingStatus::NOT_SET || $t === null) {
                return $o ?? ManufacturingStatus::NOT_SET;
            }

            return $t;
        }, $target, $other, 'manufacturing_status');

        //Merge provider reference
        $this->useCallback(function (InfoProviderReference $t, InfoProviderReference $o): InfoProviderReference {
            if (!$t->isProviderCreated() && $o->isProviderCreated()) {
                return $o;
            }
            return $t;
        }, $target, $other, 'providerReference');

        $this->mergeEdaInfo($target, $other);
        $this->mergeBuiltProject($target, $other);

        //Merge the collections
        $this->mergeCollectionFields($target, $other, $context);

        return $target;
    }

    /**
     * Fills the EDA fields, which are not set on the target part, with the values of the other part.
     */
    private function mergeEdaInfo(Part $target, Part $other): void
    {
        $target_info = $target->getEdaInfo();
        $other_info = $other->getEdaInfo();

        foreach (['reference_prefix', 'value', 'visibility', 'exclude_from_bom', 'exclude_from_board', 'exclude_from_sim',
            'kicad_symbol', 'kicad_footprint'] as $field) {
            $this->useCallback(
                //False is an explicit choice for the trinary fields, so only null and empty strings count as not set
                static fn(string|bool|null $t, string|bool|null $o): string|bool|null => $t === null || $t === '' ? $o : $t,
                $target_info, $other_info, $field
            );
        }
    }

    /**
     * If only the other part represents the builds of a project, then the target part takes over this role, as the
     * project would lose its build part otherwise. A part can only represent the builds of one project, so nothing is
     * changed if the target part is already a build part.
     */
    private function mergeBuiltProject(Part $target, Part $other): void
    {
        if ($target->getBuiltProject() === null) {
            $other->getBuiltProject()?->setBuildPart($target);
        }
    }

    private function comparePartAssociations(PartAssociation $t, PartAssociation $o): bool
    {
        //We compare the translation keys, as it contains info about the type and other type info
        return $t->getOther() === $o->getOther()
            && $t->getTypeTranslationKey() === $o->getTypeTranslationKey();
    }

    /**
     * Merges the project BOM entries of the other part into the target part, so the usage of the other part
     * in projects is not lost.
     * If a project does not use the target part yet, the existing entry is simply re-pointed to the target part
     * (instead of deleting it and creating a new one for the target part - this also means we never introduce a
     * new, unpersisted entity here, so we don't need to cascade-persist anything).
     * If a project already uses the target part, the quantity/name/mountnames/comment/price of the other part's
     * entry are merged into that existing entry, and the now-redundant other entry is removed from the project.
     */
    private function mergeProjectBomEntries(Part $target, Part $other): void
    {
        foreach ($other->getProjectBomEntries()->toArray() as $entry) {
            $project = $entry->getProject();

            //Check if the target part is already used in the same project
            $existing = null;
            foreach ($target->getProjectBomEntries() as $targetEntry) {
                if ($targetEntry->getProject() === $project) {
                    $existing = $targetEntry;
                    break;
                }
            }

            if ($existing !== null) {
                //Merge the quantity, name, mountnames, comment and price into the existing entry
                $existing->setQuantity($existing->getQuantity() + $entry->getQuantity());
                $this->useCallback(function (?string $tn, ?string $on): ?string {
                    if ($tn === null || trim($tn) === '') {
                        return $on;
                    }
                    if ($on === null || trim($on) === '') {
                        return $tn;
                    }
                    if ($this->areStringsEqual($tn, $on)) {
                        return $tn;
                    }
                    return trim($tn) . ' / ' . trim($on);
                }, $existing, $entry, 'name');
                $this->mergeTags($existing, $entry, 'mountnames');
                $this->mergeTextWithSeparator($existing, $entry, 'comment');
                //Prices are only set on non-part BOM entries, but merge them defensively too, in case that ever changes
                $this->useOtherValueIfNotNull($existing, $entry, 'price');
                $this->useOtherValueIfNotNull($existing, $entry, 'price_currency');
                //The other entry is now redundant, so remove it from its project
                $project?->removeBomEntry($entry);
            } else {
                //No entry for this project yet, so just re-point this entry to the target part
                $target->addProjectBomEntry($entry);
            }

            //Detach it from the other part's in-memory collection in any case, so that the part-deletion listener
            //(which unlinks/renames the entries still on the removed part) does not touch an entry that has
            //already been re-pointed to the target part or merged away.
            $other->removeProjectBomEntry($entry);
        }
    }

    private function mergeCollectionFields(Part $target, Part $other, array $context): void
    {
        /********************************************************************************
         * Merge collections
         ********************************************************************************/

        //Lots from different parts are never considered equal, so we just merge them together
        $this->mergeCollections($target, $other, 'partLots');
        $this->mergeAttachments($target, $other);
        $this->mergeParameters($target, $other);

        // Merge the project BOM entries, so the usage of the other part in projects is not lost.
        $this->mergeProjectBomEntries($target, $other);

        //Merge the associations
        $this->mergeCollections($target, $other, 'associated_parts_as_owner', $this->comparePartAssociations(...));

        //An association between the two merged parts would associate the target with itself, or with the deleted part
        foreach ($target->getAssociatedPartsAsOwner()->toArray() as $association) {
            if ($association->getOther() === $target || $association->getOther() === $other) {
                $target->removeAssociatedPartsAsOwner($association);
            }
        }

        //We have to recreate the associations towards the other part, as they are not created by the merger
        foreach ($other->getAssociatedPartsAsOther() as $association) {
            //Skip associations between the merged parts (see above)
            if ($association->getOwner() === $target || $association->getOwner() === $other) {
                continue;
            }

            //Clone the association
            $clone = clone $association;
            //Set the target part as the other part
            $clone->setOther($target);
            $owner = $clone->getOwner();
            if (!$owner) {
                continue;
            }
            //Ensure that the association is not already present
            foreach ($owner->getAssociatedPartsAsOwner() as $existing_association) {
                if ($this->comparePartAssociations($existing_association, $clone)) {
                    continue 2;
                }
            }

            //Add the association to the owner
            $owner->addAssociatedPartsAsOwner($clone);
        }

        // Merge orderdetails, considering same supplier+part number as duplicates
        $this->mergeCollections($target, $other, 'orderdetails', function (Orderdetail $t, Orderdetail $o) {
            // If supplier and part number match, merge the orderdetails
            if ($t->getSupplier() === $o->getSupplier() && $t->getSupplierPartNr() === $o->getSupplierPartNr()) {
                // Update URL if target doesn't have one
                if (empty($t->getSupplierProductUrl(false)) && !empty($o->getSupplierProductUrl(false))) {
                    $t->setSupplierProductUrl($o->getSupplierProductUrl(false));
                }
                // The available amount is volatile information, so unlike the other fields the newer value wins here.
                // A value of null means that the stock is unknown, which must not overwrite a known one, and an
                // older value (e.g. from a part which has not been updated for a while) must not overwrite a newer one.
                $other_stock_time = $o->getAvailableAmountUpdatedAt();
                $target_stock_time = $t->getAvailableAmountUpdatedAt();
                if ($o->getAvailableAmount() !== null && $other_stock_time !== null
                    && ($target_stock_time === null || $other_stock_time >= $target_stock_time)) {
                    $t->setAvailableAmount($o->getAvailableAmount(), $other_stock_time);
                }
                // Merge price details: add new ones, update empty ones, keep existing non-empty ones
                // A price tier is identified by its quantity alone, because that is what makes it unique
                // within an orderdetail (see the UniqueEntity constraint on Pricedetail). Taking the currency
                // into account as well would add a second tier for the same quantity whenever a provider
                // quotes in another currency than the one stored, and the part could not be saved afterwards.
                foreach ($o->getPricedetails() as $otherPrice) {
                    $found = false;
                    foreach ($t->getPricedetails() as $targetPrice) {
                        if ($targetPrice->getMinDiscountQuantity() === $otherPrice->getMinDiscountQuantity()) {
                            // Only update price if the existing one is zero/empty (most logical)
                            if ($targetPrice->getPrice()->isZero()) {
                                $targetPrice->setPrice($otherPrice->getPrice());
                                $targetPrice->setPriceRelatedQuantity($otherPrice->getPriceRelatedQuantity());
                                // The amount is meaningless without the currency it was quoted in
                                $targetPrice->setCurrency($otherPrice->getCurrency());
                            }
                            $found = true;
                            break;
                        }
                    }
                    // Add completely new price tiers
                    if (!$found) {
                        $clonedPrice = clone $otherPrice;
                        $clonedPrice->setOrderdetail($t);
                        $t->addPricedetail($clonedPrice);
                    }
                }
                return true; // Consider them equal so the other one gets skipped
            }
            return false; // Different supplier/part number, add as new
        });
        //The pricedetails are not correctly assigned to the new orderdetails, so fix that
        foreach ($target->getOrderdetails() as $orderdetail) {
            foreach ($orderdetail->getPricedetails() as $pricedetail) {
                $pricedetail->setOrderdetail($orderdetail);
            }
        }
    }
}
