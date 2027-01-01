<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\State\Mcp;

use App\Entity\Parts\Part;
use App\Mcp\DTO\MovePartStockInput;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Settings\AISettings\McpSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Moves stock between two lots of a part, mirroring PartController::withdrawAddHandler()'s 'move' action. All stock
 * math, rounding and logging is delegated to PartLotWithdrawAddHelper; lot resolution, authorization, timestamp
 * handling, the editing-enabled guard and process()/error-wrapping are all inherited - see AbstractPartLotStockProcessor.
 */
final class MovePartStockProcessor extends AbstractPartLotStockProcessor
{
    public function __construct(
        EntityManagerInterface $entityManager,
        AuthorizationCheckerInterface $authorizationChecker,
        McpSettings $mcpSettings,
        private readonly PartLotWithdrawAddHelper $withdrawAddHelper,
    ) {
        parent::__construct($entityManager, $authorizationChecker, $mcpSettings);
    }

    protected function adjustStock(mixed $data): Part
    {
        if (!$data instanceof MovePartStockInput) {
            throw new \InvalidArgumentException('Expected MovePartStockInput');
        }

        $lot = $this->resolveLot($data->lotId);
        $target = $this->resolveLot($data->targetLotId);
        $this->authorize('move', $lot);
        $this->authorize('move', $target);
        $timestamp = $this->parseTimestamp($data->timestamp);
        //Resolve the part before moving, since the lot may be removed (deleteLotIfEmpty) during the call
        $part = $this->resolvePart($lot);

        //PartStockChangedLogEntry::move() requires a non-nullable string comment, unlike this helper's own signature
        //Lock both lots while moving, so that stock reserved concurrently for a planned build can not be taken
        $this->withdrawAddHelper->withLockedLots([$lot, $target], function () use ($lot, $target, $data, $timestamp): void {
            //The lots were reloaded by locking them, so check the permissions (which can depend on the owner) again
            $this->authorize('move', $lot);
            $this->authorize('move', $target);
            $this->withdrawAddHelper->move($lot, $target, $data->amount, $data->comment ?? '', $timestamp, $data->deleteLotIfEmpty);
        });

        return $part;
    }
}
