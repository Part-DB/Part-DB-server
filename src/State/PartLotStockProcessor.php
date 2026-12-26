<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\PartLotStock\AddStockInput;
use App\ApiResource\PartLotStock\StocktakeInput;
use App\ApiResource\PartLotStock\WithdrawStockInput;
use App\Entity\Parts\PartLot;
use App\Exceptions\StockConflictException;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Changes the stock of a part lot via the API, with the same rules as the web interface. The permissions are checked by
 * the security expressions of the operations.
 *
 * @implements ProcessorInterface<WithdrawStockInput|AddStockInput|StocktakeInput, PartLot>
 */
final readonly class PartLotStockProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PartLotWithdrawAddHelper $withdrawAddHelper,
        private EventCommentHelper $commentHelper,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PartLot
    {
        $lot = $this->entityManager->find(PartLot::class, $uriVariables['id']);
        if (!$lot instanceof PartLot) {
            throw new NotFoundHttpException('Part lot not found.');
        }

        //The comment can also be given by the _comment query parameter, like for all other endpoints
        $comment = $data->comment ?? $this->commentHelper->getMessage() ?? '';

        //The lot is locked and reloaded, so that concurrent changes are not overwritten
        $this->withdrawAddHelper->withLockedLots([$lot], function () use ($data, $lot, $comment): void {
            if (!$data instanceof StocktakeInput && $lot->isInstockUnknown()) {
                throw new StockConflictException('The stock of this part lot is unknown. Perform a stocktake first.');
            }

            if ($data instanceof WithdrawStockInput) {
                $this->withdrawAddHelper->withdraw($lot, $data->amount, $comment);
            } elseif ($data instanceof AddStockInput) {
                if (!$this->withdrawAddHelper->canAdd($lot)) {
                    throw new StockConflictException('The storage location of this part lot is marked as full.');
                }
                $this->withdrawAddHelper->add($lot, $data->amount, $comment);
            } else {
                $this->withdrawAddHelper->stocktake($lot, $data->amount, $comment);
            }
        });

        return $lot;
    }
}
