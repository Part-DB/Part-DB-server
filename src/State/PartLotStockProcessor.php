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
use App\ApiResource\PartLotStock\MoveStockInput;
use App\ApiResource\PartLotStock\StocktakeInput;
use App\ApiResource\PartLotStock\WithdrawStockInput;
use App\Entity\Parts\PartLot;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Changes the stock of a part lot via the API, with the same rules as the web interface. The permissions are checked by
 * the security expressions of the operations, except for the target of a move, which is only known by the processor.
 *
 * @implements ProcessorInterface<WithdrawStockInput|AddStockInput|MoveStockInput|StocktakeInput, PartLot>
 */
final readonly class PartLotStockProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PartLotWithdrawAddHelper $withdrawAddHelper,
        private EventCommentHelper $commentHelper,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PartLot
    {
        $lot = $this->entityManager->find(PartLot::class, $uriVariables['id']);
        if (!$lot instanceof PartLot) {
            throw new NotFoundHttpException('Part lot not found.');
        }

        $lots = [$lot];
        if ($data instanceof MoveStockInput) {
            if (!$this->authorizationChecker->isGranted('read', $data->target) || !$this->authorizationChecker->isGranted('move', $data->target)) {
                throw new AccessDeniedException('You are not allowed to move stock to the target part lot.');
            }
            $lots[] = $data->target;
        }

        //The comment can also be given by the _comment query parameter, like for all other endpoints
        $comment = $data->comment ?? $this->commentHelper->getMessage() ?? '';

        if (!$data instanceof StocktakeInput && !$lot->getPart()->useFloatAmount() && round($data->amount) <= 0) {
            throw new UnprocessableEntityHttpException('The amount must be at least one piece, as this part is counted in whole pieces.');
        }

        //The lots are locked and reloaded, so that concurrent changes are not overwritten
        $this->withdrawAddHelper->withLockedLots($lots, function () use ($data, $lot, $comment): void {
            //The lots were reloaded by locking them: their owner (which the permissions can depend on) could have been
            //changed since the permissions were checked
            $permission = match (true) {
                $data instanceof WithdrawStockInput => 'withdraw',
                $data instanceof AddStockInput => 'add',
                $data instanceof MoveStockInput => 'move',
                default => 'stocktake',
            };
            foreach ($data instanceof MoveStockInput ? [$lot, $data->target] : [$lot] as $locked_lot) {
                if (!$this->authorizationChecker->isGranted('read', $locked_lot) || !$this->authorizationChecker->isGranted($permission, $locked_lot)) {
                    throw new AccessDeniedException('You are not allowed to change the stock of this part lot anymore.');
                }
            }

            if ($data instanceof WithdrawStockInput) {
                $this->withdrawAddHelper->withdraw($lot, $data->amount, $comment);
            } elseif ($data instanceof AddStockInput) {
                $this->withdrawAddHelper->add($lot, $data->amount, $comment);
            } elseif ($data instanceof MoveStockInput) {
                $this->withdrawAddHelper->move($lot, $data->target, $data->amount, $comment);
            } else {
                $this->withdrawAddHelper->stocktake($lot, $data->amount, $comment);
            }
        });

        return $lot;
    }
}
