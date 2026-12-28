<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parts\PartLot;
use App\Exceptions\StockConflictException;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\LogSystem\EventLogger;
use App\Services\Misc\TransactionHelper;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @see \App\Tests\Services\Parts\PartLotWithdrawAddHelperTest
 */
final readonly class PartLotWithdrawAddHelper
{
    public function __construct(private EventLogger $eventLogger,
        private EventCommentHelper $eventCommentHelper, private EntityManagerInterface $entityManager,
        private TransactionHelper $transactionHelper)
    {
    }

    /**
     * Locks the given part lots in the database (pessimistic write lock) and reloads them, so that their amount and
     * reservations reflect the current database state and can not be changed by concurrent requests (e.g. a planned
     * build reserving the same stock) until the running transaction ends. Must be called inside a transaction and
     * before the lots are modified, as unsaved changes of the lots are discarded. Lots without ID are ignored.
     * The lots are locked in the order of their IDs, so that concurrent requests can not deadlock each other.
     *
     * On MySQL/MariaDB (REPEATABLE READ), this should be the first query of the transaction: the reservations of the
     * lots are loaded afterward with normal (non-locking) queries, which see the state at the first such query of the
     * transaction. Reservations of the locked lots can not be added concurrently (planning locks the lots, too).
     *
     * @throws StockConflictException If one of the lots was deleted in the meantime
     */
    public function lockLots(PartLot ...$lots): void
    {
        $ids = [];
        foreach ($lots as $lot) {
            if ($lot->getID() !== null) {
                $ids[$lot->getID()] = $lot->getID();
            }
        }

        //Reloads the lots, so that their amount and reservations reflect the locked, current database state
        $locked = $this->entityManager->getRepository(PartLot::class)->findAndLockByIDs(array_values($ids));

        //A lot that was deleted in the meantime is not returned (and not reloaded), so its stale amount would be used
        if (count($locked) !== count($ids)) {
            throw new StockConflictException('A part lot was deleted in the meantime!');
        }
    }

    /**
     * Runs the given operation in a database transaction, with the given lots locked and reloaded (see lockLots()).
     * Afterward, the changes are flushed and committed. If the operation throws an exception, everything is rolled back.
     * @template T
     * @param  PartLot[]  $lots
     * @param  callable(): T  $operation
     * @return T The return value of the operation
     * @throws StockConflictException If one of the lots was deleted in the meantime
     */
    public function withLockedLots(array $lots, callable $operation): mixed
    {
        return $this->transactionHelper->inTransaction(function () use ($lots, $operation): mixed {
            $this->lockLots(...$lots);

            return $operation();
        });
    }

    /**
     * Like withLockedLots(), but the operation can abort without throwing an exception: if it returns null, the changes
     * are flushed and committed; any other value (e.g. an error message for the user) rolls everything back and is
     * returned. Exceptions thrown by the operation also roll everything back and are rethrown.
     * @template T
     * @param  PartLot[]  $lots
     * @param  callable(): (T|null)  $operation
     * @return T|null Null if the changes were committed, otherwise the value the operation aborted with
     * @throws StockConflictException If one of the lots was deleted in the meantime
     */
    public function tryWithLockedLots(array $lots, callable $operation): mixed
    {
        return $this->transactionHelper->tryInTransaction(function () use ($lots, $operation): mixed {
            $this->lockLots(...$lots);

            return $operation();
        });
    }

    /**
     * Checks whether the given part can
     */
    public function canAdd(PartLot $partLot): bool
    {
        //We cannot add or withdraw parts from lots with unknown instock value.
        if($partLot->isInstockUnknown()) {
            return false;
        }

        //So far all other restrictions are defined at the storelocation level
        if(!$partLot->getStorageLocation() instanceof StorageLocation) {
            return true;
        }
        //We can not add parts if the storage location of the lot is marked as full
        return !$partLot->getStorageLocation()->isFull();
    }

    public function canWithdraw(PartLot $partLot): bool
    {
        //We cannot add or withdraw parts from lots with unknown instock value.
        if ($partLot->isInstockUnknown()) {
            return false;
        }
        //Part must contain more than 0 parts that are not already reserved for a planned build
        return $partLot->getAvailableAmount() > 0;
    }

    /**
     * Withdraw the specified amount of parts from the given part lot.
     * Please note that the changes are not flushed to DB yet, you have to do this yourself
     * @param  PartLot  $partLot The partLot from which the instock should be taken (which value should be decreased)
     * @param  float  $amount The amount of parts that should be taken from the part lot
     * @param  string|null  $comment The optional comment describing the reason for the withdrawal
     * @param  \DateTimeInterface|null  $action_timestamp The optional timestamp, where the action happened. Useful if the action happened in the past, and the log entry is created afterwards.
     * @param bool  $delete_lot_if_empty If true, the part lot will be deleted if the amount is 0 after the withdrawal.
     */
    public function withdraw(PartLot $partLot, float $amount, ?string $comment = null, ?\DateTimeInterface $action_timestamp = null, bool $delete_lot_if_empty = false): void
    {
        //Ensure that amount is positive
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be positive');
        }

        $part = $partLot->getPart();

        $amount = $this->roundAmount($part, $amount);

        //Ensure that we can withdraw from the part lot
        if ($partLot->isInstockUnknown()) {
            throw new StockConflictException('Cannot withdraw from this part lot: its stock is unknown! Perform a stocktake first.');
        }

        //Ensure that there is enough stock (not already reserved for a planned build) to withdraw
        if ($amount > $partLot->getAvailableAmount()) {
            throw new StockConflictException(sprintf('Not enough stock to withdraw %s: only %s are available (%s in stock, of which %s are reserved for planned builds)!',
                $amount, $partLot->getAvailableAmount(), $partLot->getAmount(), $partLot->getReservedAmount()));
        }

        //Subtract the amount from the part lot (rounded, so that floating point noise does not accumulate)
        $oldAmount = $partLot->getAmount();
        $partLot->setAmount(round($oldAmount - $amount, PartLot::AMOUNT_PRECISION));

        $event = PartStockChangedLogEntry::withdraw($partLot, $oldAmount, $partLot->getAmount(), $part->getAmountSum() , $comment, $action_timestamp);
        $this->eventLogger->log($event);

        //Apply the comment also to global events, so it gets associated with the elementChanged log entry
        if (!$this->eventCommentHelper->isMessageSet() && ($comment !== null && $comment !== '')) {
            $this->eventCommentHelper->setMessage($comment);
        }

        //A lot that still has reservations for planned builds must be kept (even fractional reservations, that are
        //rounded away for parts counted in whole pieces)
        if ($delete_lot_if_empty && $partLot->getAmount() === 0.0 && $partLot->getReservations()->isEmpty()) {
            $this->entityManager->remove($partLot);
        }
    }

    /**
     * Add the specified amount of parts to the given part lot.
     * Please note that the changes are not flushed to DB yet, you have to do this yourself
     * @param  PartLot  $partLot The partLot from which the instock should be taken (which value should be decreased)
     * @param  float  $amount The amount of parts that should be taken from the part lot
     * @param  string|null  $comment The optional comment describing the reason for the withdrawal
     * @param  \DateTimeInterface|null  $action_timestamp The optional timestamp, where the action happened. Useful if the action happened in the past, and the log entry is created afterwards.
     * @return PartLot The modified part lot
     */
    public function add(PartLot $partLot, float $amount, ?string $comment = null, ?\DateTimeInterface $action_timestamp = null): PartLot
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be positive');
        }

        $part = $partLot->getPart();

        $amount = $this->roundAmount($part, $amount);

        //Ensure that we can add to the part lot
        if (!$this->canAdd($partLot)) {
            throw $this->canNotAddException($partLot);
        }

        $oldAmount = $partLot->getAmount();
        $partLot->setAmount(round($oldAmount + $amount, PartLot::AMOUNT_PRECISION));

        $event = PartStockChangedLogEntry::add($partLot, $oldAmount, $partLot->getAmount(), $part->getAmountSum() , $comment, $action_timestamp);
        $this->eventLogger->log($event);

        //Apply the comment also to global events, so it gets associated with the elementChanged log entry
        if (!$this->eventCommentHelper->isMessageSet() && ($comment !== null && $comment !== '')) {
            $this->eventCommentHelper->setMessage($comment);
        }

        return $partLot;
    }

    /**
     * Rounds the amount to whole pieces, if the part is counted that way.
     * @throws \InvalidArgumentException If nothing remains after rounding. This would do nothing, but still be logged as a stock change
     */
    private function roundAmount(Part $part, float $amount): float
    {
        if ($part->useFloatAmount()) {
            return $amount;
        }

        $amount = round($amount);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be at least one piece, as this part is counted in whole pieces');
        }

        return $amount;
    }

    private function canNotAddException(PartLot $partLot): StockConflictException
    {
        return new StockConflictException($partLot->isInstockUnknown()
            ? 'Cannot add to this part lot: its stock is unknown! Perform a stocktake first.'
            : 'Cannot add to this part lot: its storage location is marked as full!');
    }

    /**
     * Move the specified amount of parts from the given source part lot to the given target part lot.
     * Please note that the changes are not flushed to DB yet, you have to do this yourself
     * @param  PartLot  $origin The part lot from which the parts should be taken
     * @param  PartLot  $target The part lot to which the parts should be added
     * @param  float  $amount The amount of parts that should be moved
     * @param  string|null  $comment A comment describing the reason for the move
     * @param  \DateTimeInterface|null  $action_timestamp The optional timestamp, where the action happened. Useful if the action happened in the past, and the log entry is created afterwards.
     * @param bool  $delete_lot_if_empty If true, the part lot will be deleted if the amount is 0 after the withdrawal.
     * @param PartStockChangedLogEntry|null  $undone_move The earlier move that is undone by this one, so that it can not be undone again
     */
    public function move(PartLot $origin, PartLot $target, float $amount, ?string $comment = null, ?\DateTimeInterface $action_timestamp = null, bool $delete_lot_if_empty = false,
        ?PartStockChangedLogEntry $undone_move = null): void
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be positive');
        }

        $part = $origin->getPart();

        //Ensure that both part lots belong to the same part
        if($origin->getPart() !== $target->getPart()) {
            throw new StockConflictException('Cannot move stock between different parts!');
        }

        //This would do nothing, but still be logged as a move
        if ($origin === $target) {
            throw new StockConflictException('Cannot move stock from a part lot to itself!');
        }

        if ($undone_move !== null && !$part->useFloatAmount() && round($amount) <= 0) {
            //Can happen, if the unit of the part was changed since the original move
            throw new StockConflictException('The moved amount is less than one piece, so it can not be moved back!');
        }
        $amount = $this->roundAmount($part, $amount);

        //Ensure that we can withdraw from origin and add to target
        if ($origin->isInstockUnknown()) {
            throw new StockConflictException('Cannot move stock from this part lot: its stock is unknown! Perform a stocktake first.');
        }
        if (!$this->canAdd($target)) {
            throw $this->canNotAddException($target);
        }

        //Ensure that there is enough stock (not already reserved for a planned build) to withdraw
        if ($amount > $origin->getAvailableAmount()) {
            throw new StockConflictException(sprintf('Not enough stock to move %s: only %s are available (%s in stock, of which %s are reserved for planned builds)!',
                $amount, $origin->getAvailableAmount(), $origin->getAmount(), $origin->getReservedAmount()));
        }

        $oldOriginAmount = $origin->getAmount();

        //Subtract the amount from the part lot (rounded, so that floating point noise does not accumulate)
        $origin->setAmount(round($origin->getAmount() - $amount, PartLot::AMOUNT_PRECISION));
        //And add it to the target
        $target->setAmount(round($target->getAmount() + $amount, PartLot::AMOUNT_PRECISION));

        $event = PartStockChangedLogEntry::move($origin, $oldOriginAmount, $origin->getAmount(), $part->getAmountSum() , $comment, $target, $action_timestamp);
        if ($undone_move !== null) {
            $event->setUndoneMove($undone_move);
        }
        $this->eventLogger->log($event);

        //Apply the comment also to global events, so it gets associated with the elementChanged log entry
        if (!$this->eventCommentHelper->isMessageSet() && ($comment !== null && $comment !== '')) {
            $this->eventCommentHelper->setMessage($comment);
        }

        //A lot that still has reservations for planned builds must be kept
        if ($delete_lot_if_empty && $origin->getAmount() === 0.0 && $origin->getReservations()->isEmpty()) {
            $this->entityManager->remove($origin);
        }
    }

    /**
     * Perform a stocktake for the given part lot, setting the amount to the given actual amount.
     * Please note that the changes are not flushed to DB yet, you have to do this yourself
     * @param  PartLot  $lot
     * @param  float  $actualAmount
     * @param  string|null  $comment
     * @param  \DateTimeInterface|null  $action_timestamp
     * @return void
     */
    public function stocktake(PartLot $lot, float $actualAmount, ?string $comment = null, ?\DateTimeInterface $action_timestamp = null): void
    {
        if ($actualAmount < 0) {
            throw new \InvalidArgumentException('Actual amount must be non-negative');
        }

        $part = $lot->getPart();

        //Check whether we have to round the amount
        if (!$part->useFloatAmount()) {
            $actualAmount = round($actualAmount);
        }

        $oldAmount = $lot->getAmount();
        //Clear any unknown status when doing a stocktake, as we now have a known amount
        $lot->setInstockUnknown(false);
        $lot->setAmount($actualAmount);
        if ($action_timestamp) {
            $lot->setLastStocktakeAt(\DateTimeImmutable::createFromInterface($action_timestamp));
        } else {
            $lot->setLastStocktakeAt(new \DateTimeImmutable()); //Use now if no timestamp is given
        }

        $event = PartStockChangedLogEntry::stocktake($lot, $oldAmount, $lot->getAmount(), $part->getAmountSum() , $comment, $action_timestamp);
        $this->eventLogger->log($event);

        //Apply the comment also to global events, so it gets associated with the elementChanged log entry
        if (!$this->eventCommentHelper->isMessageSet() && ($comment !== null && $comment !== '')) {
            $this->eventCommentHelper->setMessage($comment);
        }
    }
}
