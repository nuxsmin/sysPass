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

namespace SP\Domain\Database\Ports;

use PDO;

use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Dtos\QueryResult;

/**
 * Interface DatabaseInterface
 */
interface DatabaseInterface
{
    /**
     * Perform any type of query
     *
     * @throws QueryException
     * @throws ConstraintException
     */
    public function runQuery(QueryDataInterface $queryData, bool $fullCount = false): QueryResult;

    /**
     * Don't fetch records and return prepared statement.
     *
     * @param array<int, mixed> $options
     *
     * @return iterable<int, mixed>
     */
    public function doFetchWithOptions(
        QueryDataInterface $queryData,
        array $options = [],
        int $mode = PDO::FETCH_DEFAULT,
        ?bool $buffered = true
    ): iterable;

    /** @param callable(): void $read All database reads in this operation share one read-only snapshot. */
    public function withReadSnapshot(callable $read): void;

    public function beginTransaction(): bool;

    public function beginSerializableTransaction(): bool;

    public function endTransaction(): bool;

    public function rollbackTransaction(): bool;

    /**
     * Execute a raw query
     *
     * @param string $query
     * @throws QueryException
     */
    public function runQueryRaw(string $query): void;
}
