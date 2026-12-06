<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Entity\Parts\StorageLocation;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parts\PartLot;
use App\Exceptions\StockConflictException;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\LogSystem\EventLogger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * @see \App\Tests\Services\Parts\PartLotWithdrawAddHelperTest
 */
final readonly class PartLotWithdrawAddHelper
{
    public function __construct(private EventLogger $eventLogger,
        private EventCommentHelper $eventCommentHelper, private EntityManagerInterface $entityManager)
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
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Part lots can only be locked inside a transaction!');
        }

        $ids = [];
        foreach ($lots as $lot) {
            if ($lot->getID() !== null) {
                $ids[$lot->getID()] = $lot->getID();
            }
        }

        if ($ids === []) {
            return;
        }

        //Use a query instead of EntityManager::refresh(): refreshing a PartLot also joins its (nullable, eagerly
        //fetched) storage location, and PostgreSQL does not allow "FOR UPDATE" on the nullable side of an outer join.
        //The hint makes the query overwrite the already loaded entities (amount, reservations) with the locked,
        //current database state. Ordering by ID locks the rows in a fixed order, so concurrent requests can not
        //deadlock each other.
        $locked = $this->entityManager->createQueryBuilder()
            ->select('lot')
            ->from(PartLot::class, 'lot')
            ->where('lot.id IN (:ids)')
            ->orderBy('lot.id', 'ASC')
            ->setParameter('ids', array_values($ids))
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        //A lot that was deleted in the meantime is not returned (and not reloaded), so its stale amount would be used
        if (count($locked) !== count($ids)) {
            throw new StockConflictException('A part lot was deleted in the meantime!');
        }
    }

    /**
     * Runs the given operation in a database transaction, with the given lots locked and reloaded (see lockLots()).
     * The changes are flushed and committed afterward. If the operation throws an exception, everything is rolled
     * back and the exception is rethrown.
     * @template T
     * @param  PartLot[]  $lots
     * @param  callable(): T  $operation
     * @return T
     */
    public function withLockedLots(array $lots, callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->lockLots(...$lots);
            $result = $operation();
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * Like withLockedLots(), but the operation can abort without throwing an exception: if it returns null, the changes
     * are flushed and committed; any other value (e.g. an error message for the user) rolls everything back and is
     * returned. Exceptions thrown by the operation also roll everything back and are rethrown.
     * @template T
     * @param  PartLot[]  $lots
     * @param  callable(): (T|null)  $operation
     * @return T|null Null if the changes were committed, otherwise the value the operation aborted with
     */
    public function tryWithLockedLots(array $lots, callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->lockLots(...$lots);
            $abort = $operation();
            if ($abort !== null) {
                $connection->rollBack();
                return $abort;
            }
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return null;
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

        //Check whether we have to round the amount
        if (!$part->useFloatAmount()) {
            $amount = round($amount);
        }

        //Ensure that we can withdraw from the part lot
        if ($partLot->isInstockUnknown()) {
            throw new \RuntimeException("Cannot withdraw from this part lot!");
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

        //Check whether we have to round the amount
        if (!$part->useFloatAmount()) {
            $amount = round($amount);
        }

        //Ensure that we can add to the part lot
        if (!$this->canAdd($partLot)) {
            throw new \RuntimeException("Cannot add to this part lot!");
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
     * Move the specified amount of parts from the given source part lot to the given target part lot.
     * Please note that the changes are not flushed to DB yet, you have to do this yourself
     * @param  PartLot  $origin The part lot from which the parts should be taken
     * @param  PartLot  $target The part lot to which the parts should be added
     * @param  float  $amount The amount of parts that should be moved
     * @param  string|null  $comment A comment describing the reason for the move
     * @param  \DateTimeInterface|null  $action_timestamp The optional timestamp, where the action happened. Useful if the action happened in the past, and the log entry is created afterwards.
     * @param bool  $delete_lot_if_empty If true, the part lot will be deleted if the amount is 0 after the withdrawal.
     */
    public function move(PartLot $origin, PartLot $target, float $amount, ?string $comment = null, ?\DateTimeInterface $action_timestamp = null, bool $delete_lot_if_empty = false): void
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be positive');
        }

        $part = $origin->getPart();

        //Ensure that both part lots belong to the same part
        if($origin->getPart() !== $target->getPart()) {
            throw new \RuntimeException("Cannot move instock between different parts!");
        }

        //Check whether we have to round the amount
        if (!$part->useFloatAmount()) {
            $amount = round($amount);
        }

        //Ensure that we can withdraw from origin and add to target
        if ($origin->isInstockUnknown() || !$this->canAdd($target)) {
            throw new \RuntimeException("Cannot move instock between these part lots!");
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
