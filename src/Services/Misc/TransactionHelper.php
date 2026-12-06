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

namespace App\Services\Misc;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs operations in a database transaction. Unlike EntityManager::wrapInTransaction(), the entity manager is not
 * closed if the operation fails, and an operation can abort (roll back) without throwing an exception.
 */
final readonly class TransactionHelper
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Runs the given operation in a transaction, and flushes and commits its changes afterward. If the operation
     * throws an exception, everything is rolled back and the exception is rethrown.
     * @template T
     * @param  callable(): T  $operation
     * @return T The return value of the operation
     */
    public function inTransaction(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $result = $operation();
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        return $result;
    }

    /**
     * Like inTransaction(), but the operation can abort without throwing an exception: if it returns null, the
     * changes are flushed and committed; any other value (e.g. an error message for the user) rolls everything back
     * and is returned. Unsaved changes of the aborted operation stay in the entity manager, so the caller might want
     * to clear it.
     * @template T
     * @param  callable(): (T|null)  $operation
     * @return T|null Null if the changes were committed, otherwise the value the operation aborted with
     */
    public function tryInTransaction(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $abort = $operation();
            if ($abort !== null) {
                $connection->rollBack();

                return $abort;
            }
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        return null;
    }
}
