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
namespace App\Validator\Constraints\ProjectSystem;

use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Helpers\Projects\ProjectBuildRequest;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

class ValidProjectBuildRequestValidator extends ConstraintValidator
{
    private function buildViolationForLot(PartLot $partLot, string $message): ConstraintViolationBuilderInterface
    {
        return $this->context->buildViolation($message)
            ->atPath('lot_' . $partLot->getID())
            ->setParameter('{{ lot }}', $partLot->getName());
    }

    public function validate($value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidProjectBuildRequest) {
            throw new UnexpectedTypeException($constraint, ValidProjectBuildRequest::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!$value instanceof ProjectBuildRequest) {
            throw new UnexpectedTypeException($value, ProjectBuildRequest::class);
        }

        $this->validateBuildsPartLot($value);

        //BOM entries using the same part share the lots of that part, so validate per part
        foreach ($value->getPartGroups() as $group) {
            $bom_entry = $group['entries'][0];
            $withdraw_sum = $value->getWithdrawAmountSum($bom_entry);
            $needed_amount = $value->getNeededAmountForPart($group['part']);

            foreach ($value->getPartLotsForBOMEntry($bom_entry) as $lot) {
                $withdraw_amount = $value->getLotWithdrawAmount($lot);

                if ($withdraw_amount < 0) {
                   $this->buildViolationForLot($lot, 'validator.project_build.lot_must_not_smaller_0')
                        ->addViolation();
                }

                //An over-reserved lot (e.g. after a stocktake) has nothing available, but must not allow negative amounts
                if ($withdraw_amount > $lot->getWithdrawableAmount()) {
                    $this->buildViolationForLot($lot, 'validator.project_build.lot_must_not_bigger_than_stock')
                        ->addViolation();
                }

                if ($withdraw_sum > $needed_amount && $value->isDontCheckQuantity() === false) {
                    $this->buildViolationForLot($lot, 'validator.project_build.lot_bigger_than_needed')
                        ->addViolation();
                }

                if ($withdraw_sum < $needed_amount && $value->isDontCheckQuantity() === false) {
                    $this->buildViolationForLot($lot, 'validator.project_build.lot_smaller_than_needed')
                        ->addViolation();
                }
            }
        }
    }

    /**
     * Checks that the builds can actually be added to the selected lot of the builds part. Otherwise, the stock
     * operation would fail when the build is performed (resulting in an error 500 instead of a form error).
     */
    private function validateBuildsPartLot(ProjectBuildRequest $request): void
    {
        if (!$request->getAddBuildsToBuildsPart()) {
            return;
        }

        $lot = $request->getBuildsPartLot();
        if (!$lot instanceof PartLot) {
            return;
        }

        if ($lot->isInstockUnknown()) {
            $this->context->buildViolation('validator.project_build.builds_lot_instock_unknown')
                ->atPath('buildsPartLot')
                ->addViolation();
            return;
        }

        if ($lot->getStorageLocation() instanceof StorageLocation && $lot->getStorageLocation()->isFull()) {
            $this->context->buildViolation('validator.part_lot.location_full')
                ->atPath('buildsPartLot')
                ->addViolation();
        }
    }
}
