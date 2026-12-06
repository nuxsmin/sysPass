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

namespace SP\Infrastructure\Security\Repositories;

use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Security\Models\Eventlog as EventlogModel;
use SP\Domain\Security\Ports\EventlogRepository;
use SP\Infrastructure\Common\Repositories\BaseRepository;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Eventlog
 *
 * @template T of EventlogModel
 */
final class Eventlog extends BaseRepository implements EventlogRepository
{
    public const TABLE = 'EventLog';

    // Match the offline receipt fields checked by TotpRecoveryStorage. CASE guards JSON
    // extraction on null or invalid descriptions, and COALESCE rejects missing fields.
    private const OFFLINE_RESET_RECEIPT = <<<'SQL'
        CASE WHEN action = 'totp.reset' AND userId IS NULL AND login IS NULL AND JSON_VALID(description) = 1
        THEN COALESCE(
            CAST(JSON_UNQUOTE(JSON_EXTRACT(description, '$.authorization')) AS BINARY) = 'master_password'
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(description, '$.reason')) AS BINARY) = 'offline_last_administrator_recovery'
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(description, '$.result')) AS BINARY) = 'reset_pending'
            AND JSON_TYPE(JSON_EXTRACT(description, '$.targetUserId')) = 'INTEGER'
            AND JSON_UNQUOTE(JSON_EXTRACT(description, '$.targetUserId')) REGEXP '^[1-9][0-9]{0,4}$'
            AND LPAD(JSON_UNQUOTE(JSON_EXTRACT(description, '$.targetUserId')), 5, '0') <= '65535'
            AND JSON_TYPE(JSON_EXTRACT(description, '$.operationId')) = 'STRING'
            AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(description, '$.operationId'))) = 32
            AND CONVERT(JSON_UNQUOTE(JSON_EXTRACT(description, '$.operationId')) USING utf8mb4)
                COLLATE utf8mb4_bin NOT REGEXP '[^0-9a-f]'
            AND JSON_TYPE(JSON_EXTRACT(description, '$.caseRevision')) = 'STRING'
            AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(description, '$.caseRevision'))) = 32
            AND CONVERT(JSON_UNQUOTE(JSON_EXTRACT(description, '$.caseRevision')) USING utf8mb4)
                COLLATE utf8mb4_bin NOT REGEXP '[^0-9a-f]',
            0
        ) ELSE 0 END
        SQL;

    /**
     * Clears the event log while retaining valid offline TOTP reset receipts.
     *
     * @return bool con el resultado
     * @throws QueryException
     * @throws ConstraintException
     */
    public function clear(): bool
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(self::TABLE)
            ->where('(' . self::OFFLINE_RESET_RECEIPT . ') = 0');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while clearing the event log out'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() > 0;
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(EventlogModel::getCols())
            ->orderBy(['id DESC'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if (!empty($itemSearchData->getSeachString())) {
            $query->where(
                '(action LIKE :action OR login LIKE :login'
                . ' OR ipAddress LIKE :ipAddress OR description LIKE :description)'
            );

            $search = '%' . $itemSearchData->getSeachString() . '%';

            $query->bindValues([
                'action' => $search,
                'login' => $search,
                'ipAddress' => $search,
                'description' => $search
            ]);
        }

        $queryData = QueryData::build($query)->setMapClassName(EventlogModel::class);

        return $this->db->runQuery($queryData, true);
    }


    /**
     * @param EventlogModel $eventlog
     *
     * @return QueryResult
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(EventlogModel $eventlog): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(self::TABLE)
            ->cols($eventlog->toArray(null, ['id', 'date']))
            ->set('date', 'UNIX_TIMESTAMP()');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while adding the plugin'));

        return $this->db->runQuery($queryData);
    }
}
