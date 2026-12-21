<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\DataTables\Helpers;

use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\ProjectSystem\Project;
use App\Entity\Attachments\Attachment;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartCustomState;
use App\Services\Attachments\AttachmentURLGenerator;
use App\Services\Attachments\PartPreviewGenerator;
use App\Services\EntityURLGenerator;
use App\Services\Formatters\AmountFormatter;
use App\Services\Trees\StructuralElementPathCache;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A helper service which contains common code to render columns for part related tables
 */
readonly class PartDataTableHelper
{
    public function __construct(
        private PartPreviewGenerator $previewGenerator,
        private AttachmentURLGenerator $attachmentURLGenerator,
        private EntityURLGenerator $entityURLGenerator,
        private TranslatorInterface $translator,
        private AmountFormatter $amountFormatter,
        private StructuralElementPathCache $pathCache,
    ) {
    }

    public function renderName(Part $context): string
    {
        $icon = '';

        //Depending on the part status we show a different icon (the later conditions have higher priority)
        if ($context->isFavorite()) {
            $icon = sprintf('<i class="fa-solid fa-star fa-fw me-1" title="%s"></i>',
                $this->translator->trans('part.favorite.badge'));
        }
        if ($context->isNeedsReview()) {
            $icon = sprintf('<i class="fa-solid fa-ambulance fa-fw me-1" title="%s"></i>',
                $this->translator->trans('part.needs_review.badge'));
        }
        if ($context->getBuiltProject() instanceof Project) {
            $icon = sprintf('<i class="fa-solid fa-box-archive fa-fw me-1" title="%s"></i>',
                $this->translator->trans('part.info.projectBuildPart.hint').': '.htmlspecialchars($context->getBuiltProject()->getName()));
        }


        return sprintf(
            '<a href="%s">%s%s</a>',
            $this->entityURLGenerator->infoURL($context),
            $icon,
            htmlspecialchars($context->getName())
        );
    }

    public function renderPicture(Part $context): string
    {
        $preview_attachment = $this->previewGenerator->getTablePreviewAttachment($context);
        if (!$preview_attachment instanceof Attachment) {
            return '';
        }

        $title = htmlspecialchars($preview_attachment->getName());
        if ($preview_attachment->getFilename()) {
            $title .= ' ('.htmlspecialchars($preview_attachment->getFilename()).')';
        }

        return sprintf(
            '<img alt="%s" src="%s" data-thumbnail="%s" class="%s" data-title="%s" data-controller="elements--hoverpic">',
            'Part image',
            $this->attachmentURLGenerator->getThumbnailURL($preview_attachment),
            $this->attachmentURLGenerator->getThumbnailURL($preview_attachment, 'thumbnail_md'),
            'hoverpic part-table-image',
            $title
        );
    }

    public function renderStorageLocations(Part $context): string
    {
        $tmp = [];
        foreach ($context->getPartLots() as $lot) {
            //Ignore lots without storelocation
            if (!$lot->getStorageLocation() instanceof StorageLocation) {
                continue;
            }
            $tmp[] = sprintf(
                '<a href="%s" title="%s">%s</a>',
                $this->entityURLGenerator->listPartsURL($lot->getStorageLocation()),
                htmlspecialchars($this->pathCache->getFullPath($lot->getStorageLocation())),
                htmlspecialchars($lot->getStorageLocation()->getName())
            );
        }

        return implode('<br>', $tmp);
    }

    /**
     * Renders the names of all suppliers of this part (taken from its orderdetails), linked to their part lists.
     * Each supplier is only listed once, even if the part has multiple orderdetails for it.
     */
    public function renderSuppliers(Part $context): string
    {
        $tmp = [];
        foreach ($context->getOrderdetails() as $orderdetail) {
            $supplier = $orderdetail->getSupplier();
            //Ignore orderdetails without supplier
            if (!$supplier instanceof Supplier) {
                continue;
            }
            $tmp[$supplier->getID()] = sprintf(
                '<a href="%s" title="%s">%s</a>',
                $this->entityURLGenerator->listPartsURL($supplier),
                htmlspecialchars($this->pathCache->getFullPath($supplier)),
                htmlspecialchars($supplier->getName())
            );
        }

        return implode(', ', $tmp);
    }

    /**
     * Renders the supplier part numbers of all orderdetails of this part. A number is linked to the product page of
     * the supplier, if one is known.
     */
    public function renderSupplierPartNumbers(Part $context): string
    {
        $tmp = [];
        foreach ($context->getOrderdetails() as $orderdetail) {
            $number = $orderdetail->getSupplierPartNr();
            if ($number === '') {
                continue;
            }

            $title = $orderdetail->getSupplier()?->getName() ?? '';
            $url = $orderdetail->getSupplierProductUrl();
            //The URL can be entered freely by users, so only link to real web addresses
            if (preg_match('#^https?://#i', $url) === 1) {
                $tmp[$number] = sprintf(
                    '<a href="%s" title="%s" target="_blank" rel="noopener">%s</a>',
                    htmlspecialchars($url),
                    htmlspecialchars($title),
                    htmlspecialchars($number)
                );
            } else {
                $tmp[$number] ??= sprintf('<span title="%s">%s</span>', htmlspecialchars($title), htmlspecialchars($number));
            }
        }

        return implode(', ', $tmp);
    }

    /**
     * Renders an EDA/KiCad completeness indicator for the given part.
     * Shows icons for symbol, footprint, and value status.
     */
    public function renderEdaStatus(Part $context): string
    {
        $edaInfo = $context->getEdaInfo();
        $category = $context->getCategory();
        $footprint = $context->getFootprint();

        // Determine effective values (direct or inherited)
        $hasSymbol = $edaInfo->getKicadSymbol() !== null || $category?->getEdaInfo()->getKicadSymbol() !== null;
        $hasFootprint = $edaInfo->getKicadFootprint() !== null || $footprint?->getEdaInfo()->getKicadFootprint() !== null;
        $hasReference = $edaInfo->getReferencePrefix() !== null || $category?->getEdaInfo()->getReferencePrefix() !== null;

        $symbolInherited = $edaInfo->getKicadSymbol() === null && $category?->getEdaInfo()->getKicadSymbol() !== null;
        $footprintInherited = $edaInfo->getKicadFootprint() === null && $footprint?->getEdaInfo()->getKicadFootprint() !== null;

        $icons = [];

        // Symbol status
        if ($hasSymbol) {
            $title = $this->translator->trans('eda.status.symbol_set');
            $class = $symbolInherited ? 'text-info' : 'text-success';
            $icons[] = sprintf('<i class="fa-solid fa-microchip fa-fw %s" title="%s"></i>', $class, $title);
        }

        // Footprint status
        if ($hasFootprint) {
            $title = $this->translator->trans('eda.status.footprint_set');
            $class = $footprintInherited ? 'text-info' : 'text-success';
            $icons[] = sprintf('<i class="fa-solid fa-stamp fa-fw %s" title="%s"></i>', $class, $title);
        }

        // Reference prefix status
        if ($hasReference) {
            $icons[] = sprintf('<i class="fa-solid fa-font fa-fw text-success" title="%s"></i>',
                $this->translator->trans('eda.status.reference_set'));
        }

        if (empty($icons)) {
            return '';
        }

        // Overall status: all 3 = green check, partial = yellow
        $allSet = $hasSymbol && $hasFootprint && $hasReference;
        $statusIcon = $allSet
            ? sprintf('<i class="fa-solid fa-bolt fa-fw text-success" title="%s"></i>', $this->translator->trans('eda.status.complete'))
            : sprintf('<i class="fa-solid fa-bolt fa-fw text-warning" title="%s"></i>', $this->translator->trans('eda.status.partial'));

        // Wrap in link to EDA settings tab (data-turbo=false to ensure hash is read on page load)
        $editUrl = $this->entityURLGenerator->editURL($context) . '#eda';
        return sprintf('<a href="%s" data-turbo="false">%s</a>', $editUrl, $statusIcon);
    }

    /**
     * Renders the custom state of a part as the colored badge it is configured with.
     * Returns an empty string if the part has no custom state.
     */
    public function renderPartCustomState(?PartCustomState $state): string
    {
        if ($state === null) {
            return '';
        }

        return sprintf('<span class="badge %s">%s</span>',
            htmlspecialchars($state->getBadgeClass()),
            htmlspecialchars($state->getName())
        );
    }

    public function renderAmount(Part $context): string
    {
        $amount = $context->getAmountSum();
        $expiredAmount = $context->getExpiredAmountSum();

        $ret = '';

        if ($context->isAmountUnknown()) {
            //When all amounts are unknown, we show a question mark
            if ($amount === 0.0) {
                $ret .= sprintf('<b class="text-primary" title="%s">?</b>',
                    $this->translator->trans('part_lots.instock_unknown'));
            } else { //Otherwise mark it with greater equal and the (known) amount
                $ret .= sprintf('<b class="text-primary" title="%s">≥</b>',
                    $this->translator->trans('part_lots.instock_unknown')
                );
                $ret .= htmlspecialchars($this->amountFormatter->format($amount, $context->getPartUnit()));
            }
        } else {
            $ret .= htmlspecialchars($this->amountFormatter->format($amount, $context->getPartUnit()));
        }

        //If we have expired lots, we show them in parentheses behind
        if ($expiredAmount > 0) {
            $ret .= sprintf(' <span title="%s" class="text-muted">(+%s)</span>',
                $this->translator->trans('part_lots.is_expired'),
                htmlspecialchars($this->amountFormatter->format($expiredAmount, $context->getPartUnit())));
        }

        //When the amount is below the minimum amount, we highlight the number red
        if ($context->isNotEnoughInstock()) {
            $ret = sprintf('<b class="text-danger" title="%s">%s</b>',
                $this->translator->trans('part.info.amount.less_than_desired'),
                $ret);
        }

        return $ret;
    }

    /**
     * Renders the amount of this part that is currently reserved for planned builds (over all part lots).
     * Returns an empty string if nothing is reserved.
     */
    public function renderReservedAmount(Part $context): string
    {
        $reserved = $context->getReservedAmountSum();
        if ($reserved <= 0.0) {
            return '';
        }

        return htmlspecialchars($this->amountFormatter->format($reserved, $context->getPartUnit()));
    }

    /**
     * Renders the amount of this part that is not reserved for any planned build, i.e. the amount that
     * could actually be withdrawn or used to build a project right now. Highlighted red if a lot has less stock than
     * is reserved on it (which can happen if a stocktake reduced the stock below what is still reserved).
     */
    public function renderAvailableAmount(Part $context): string
    {
        $available = $context->getAvailableAmountSum();
        $ret = htmlspecialchars($this->amountFormatter->format($available, $context->getPartUnit()));

        //Like for the amount: lots with unknown stock are not counted, so there might be more available
        if ($context->isAmountUnknown()) {
            $ret = sprintf('<b class="text-primary" title="%s">%s</b>%s',
                $this->translator->trans('part_lots.instock_unknown'),
                $available === 0.0 ? '?' : '≥',
                $available === 0.0 ? '' : $ret);
        }

        if ($context->hasOverCommittedLots()) {
            $ret = sprintf('<b class="text-danger" title="%s">%s</b>',
                $this->translator->trans('part_lots.available_amount.negative_hint'),
                $ret);
        }

        return $ret;
    }

    /**
     * Renders the best stock any supplier of this part has, as retrieved from the info providers.
     * Obsolete orderdetails and orderdetails without a known stock are ignored; if no supplier stock is known at all,
     * nothing is rendered. A stock is only meaningful together with its age, so the time it was retrieved at is
     * always shown as a tooltip.
     */
    /**
     * Renders the lead time of the manufacturer in weeks: the entered one, or else (muted) the median of the lead times
     * stated by the suppliers. The source and the note are shown as a tooltip. Nothing is rendered if no lead time is known.
     */
    public function renderManufacturerLeadTime(Part $context): string
    {
        $weeks = $context->getEffectiveManufacturerLeadTimeWeeks();
        if ($weeks === null) {
            return '';
        }

        $manual = $context->getManufacturerLeadTimeWeeks() !== null;
        $title = $this->translator->trans($manual
            ? 'part.manufacturer_lead_time.source.manual'
            : 'part.manufacturer_lead_time.source.suppliers');
        if ($manual && $context->getManufacturerLeadTimeNote() !== '') {
            $title .= ': ' . $context->getManufacturerLeadTimeNote();
        }

        $formatter = new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 1);

        return sprintf('<span class="%s" title="%s">%s</span>',
            $manual ? '' : 'text-muted',
            htmlspecialchars($title),
            htmlspecialchars($this->translator->trans('part.manufacturer_lead_time.weeks_short',
                ['%weeks%' => $formatter->format($weeks)]))
        );
    }

    public function renderSupplierAvailableAmount(Part $context): string
    {
        $best_amount = null;
        $retrieved_at = null;

        foreach ($context->getOrderdetails(true) as $orderdetail) {
            $amount = $orderdetail->getAvailableAmount();
            if ($amount === null) {
                continue;
            }

            if ($best_amount === null || $amount > $best_amount) {
                $best_amount = $amount;
                $retrieved_at = $orderdetail->getAvailableAmountUpdatedAt();
            }
        }

        if ($best_amount === null) {
            return '';
        }

        $title = $retrieved_at === null ? '' : $this->translator->trans(
            'part.supplier.available_amount.updated_at',
            ['%datetime%' => $retrieved_at->format(\DateTimeInterface::ATOM)]
        );

        return sprintf('<span class="%s" title="%s">%s</span>',
            $best_amount > 0 ? 'text-success' : 'text-danger',
            htmlspecialchars($title),
            $best_amount > 0
                ? htmlspecialchars($this->amountFormatter->format($best_amount, $context->getPartUnit()))
                : htmlspecialchars($this->translator->trans('part.supplier.available_amount.out_of_stock'))
        );
    }
}
