<?php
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

declare(strict_types=1);

namespace App\Services\LogSystem;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parts\PartLot;
use App\Exceptions\StockConflictException;
use App\Exceptions\UndoNotPossibleException;
use App\Repository\LogEntryRepository;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moving stock changes two part lots, but creates a separate log entry for each of them. Undoing only one of them would
 * create or destroy stock, so this service undoes the whole move, by moving the stock back.
 * @see \App\Tests\Controller\LogUndoDataIntegrityTest
 */
final readonly class StockMoveUndoHelper
{
    private const AMOUNT_TOLERANCE = 0.00001;

    private LogEntryRepository $repo;

    public function __construct(private EntityManagerInterface $em, private LogDataApplier $dataApplier, private ElementUndeleter $undeleter,
        private PartLotWithdrawAddHelper $withdrawAddHelper)
    {
        $this->repo = $em->getRepository(AbstractLogEntry::class);
    }

    /**
     * Returns the stock move that caused the given edit of a part lot, or null if the stock was not moved by it.
     * @throws StockConflictException If the edit can not be assigned to a single move
     */
    public function findMoveOfEdit(PartLot $lot, ElementEditedLogEntry $entry): ?PartStockChangedLogEntry
    {
        $old = $entry->getOldData()['amount'] ?? null;
        if ($old === null) {
            return null;
        }
        $new = $entry->getNewData()['amount'] ?? null;

        $moves = $this->repo->getStockMovesOfSameOperation($entry, $lot->getID());
        if ($moves === []) {
            return null;
        }

        return $this->getSingleMove(array_filter($moves, function (PartStockChangedLogEntry $move) use ($lot, $old, $new): bool {
            if ($move->getTargetID() === $lot->getID()) {
                return $this->isEqual($move->getOldStock(), $old) && ($new === null || $this->isEqual($move->getNewStock(), $new));
            }

            return $new === null || $this->isEqual($move->getChangeAmount(), $new - $old);
        }));
    }

    /**
     * Returns the stock move that emptied the given part lot, so that it was deleted, or null if there was none.
     * @param  AbstractLogEntry  $entry The log entry of the deletion
     * @throws StockConflictException If the deletion can not be assigned to a single move
     */
    public function findMoveOfDeletion(int $lotID, AbstractLogEntry $entry): ?PartStockChangedLogEntry
    {
        $moves = array_filter($this->repo->getStockMovesOfSameOperation($entry, $lotID),
            fn(PartStockChangedLogEntry $move): bool => $move->getTargetID() === $lotID && $this->isEqual($move->getNewStock(), 0));

        return $moves === [] ? null : $this->getSingleMove($moves);
    }

    /**
     * Returns the existing lots that are changed by undoing the move. They must be locked before the changes are saved.
     * @return PartLot[]
     * @throws StockConflictException If a needed lot does not exist anymore
     */
    public function getChangedLots(PartStockChangedLogEntry $move, bool $origin_deleted): array
    {
        $target = $this->getLot($move->getMoveToTargetID());

        return $origin_deleted ? [$target] : [$this->getLot($move->getTargetID()), $target];
    }

    /**
     * Undoes the edit of a part lot, that was caused by the given move. The changes are not saved yet.
     * @throws StockConflictException|UndoNotPossibleException If the stock can not be moved back
     */
    public function undoEdit(PartLot $lot, ElementEditedLogEntry $entry, PartStockChangedLogEntry $move): RevertContext
    {
        $this->checkNotUndone($move);
        $this->withdrawAddHelper->move($this->getLot($move->getMoveToTargetID()), $this->getLot($move->getTargetID()), $move->getChangeAmount(), undone_move: $move);

        //The stock is handled by the move, so that later changes of it are kept
        return $this->dataApplier->undoEdit($lot, $entry, ['amount']);
    }

    /**
     * Undeletes the part lot, that was emptied by the given move. The changes are not saved yet.
     * @throws StockConflictException|UndoNotPossibleException If the stock can not be moved back
     */
    public function undoDeletion(PartStockChangedLogEntry $move): RevertContext
    {
        $this->checkNotUndone($move);
        $target = $this->getLot($move->getMoveToTargetID());
        $context = $this->undeleter->undeleteWithChildren(PartLot::class, $move->getTargetID());
        $origin = $context->getUndeleted(PartLot::class, $move->getTargetID());
        if (!$origin instanceof PartLot) {
            throw new \LogicException('The part lot was not undeleted!');
        }

        $origin->setAmount(0);
        //The total stock of the part is written to the log, so the part must know the lot
        $target->getPart()->addPartLot($origin);
        $this->withdrawAddHelper->move($target, $origin, $move->getChangeAmount(), undone_move: $move);

        return $context;
    }

    /**
     * A move is logged as an edit of both lots, but undoing one of them already moves the stock back.
     */
    private function checkNotUndone(PartStockChangedLogEntry $move): void
    {
        if ($this->repo->isStockMoveUndone($move)) {
            throw new UndoNotPossibleException('log.undo.stock_move_already_undone');
        }
    }

    /**
     * @param PartStockChangedLogEntry[] $moves
     */
    private function getSingleMove(array $moves): PartStockChangedLogEntry
    {
        if (count($moves) !== 1) {
            throw new StockConflictException('The change of the stock can not be assigned to a single stock move!');
        }

        return array_values($moves)[0];
    }

    private function getLot(?int $id): PartLot
    {
        return ($id === null ? null : $this->em->find(PartLot::class, $id))
            ?? throw new StockConflictException('A part lot of the stock move does not exist anymore!');
    }

    private function isEqual(float $a, float $b): bool
    {
        return abs($a - $b) < self::AMOUNT_TOLERANCE;
    }
}
