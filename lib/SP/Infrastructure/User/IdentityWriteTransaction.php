<?php
declare(strict_types=1);
/**
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Infrastructure\User;

use Closure;
use PDOException;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Exceptions\TransactionCommittedException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\User\Ports\IdentityWriteTransaction as IdentityWriteTransactionPort;
use Throwable;

final readonly class IdentityWriteTransaction implements IdentityWriteTransactionPort
{
    public function __construct(private DatabaseInterface $database)
    {
    }

    public function run(Closure $operation): mixed
    {
        try {
            return $this->runTransaction($operation);
        } catch (PDOException $exception) {
            throw QueryException::error('Identity write transaction failed', null, 0, $exception);
        }
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function runTransaction(Closure $operation): mixed
    {
        // Inside an explicit serializable transaction, MariaDB takes
        // shared locks for authorization reads, including assignment queries.
        if (!$this->database->beginSerializableTransaction()) {
            throw ServiceException::error('Unable to start the identity write transaction');
        }

        try {
            $result = $operation();
            if (!$this->database->endTransaction()) {
                throw ServiceException::error('Unable to commit the identity write transaction');
            }
        } catch (TransactionCommittedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->database->rollbackTransaction();
            throw $exception;
        }

        return $result;
    }
}
