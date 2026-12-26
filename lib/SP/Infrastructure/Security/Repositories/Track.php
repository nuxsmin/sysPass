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
use SP\Domain\Security\Models\Track as TrackModel;
use SP\Domain\Security\Ports\TrackRepository;
use SP\Infrastructure\Common\Repositories\BaseRepository;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Track
 *
 * @template T of TrackModel
 */
final class Track extends BaseRepository implements TrackRepository
{
    public const TABLE = 'Track';

    private const COMPUTED_FIELDS = ['dateTime', 'dateTimeUnlock', 'tracked'];

    /**
     * @param TrackModel $track
     *
     * @return QueryResult
     * @throws ConstraintException
     * @throws QueryException
     */
    public function add(TrackModel $track): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(self::TABLE)
            ->cols($track->toArray(null, array_merge(['id', 'time'], self::COMPUTED_FIELDS)))
            ->set('time', 'UNIX_TIMESTAMP()');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating track'));

        return $this->db->runQuery($queryData);
    }

    /**
     * @param $id int
     *
     * @return int 1 if the track is now unlocked or was already unlocked, 0 if it does not exist.
     * @throws QueryException
     * @throws ConstraintException
     */
    public function unlock(int $id): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->set('timeUnlock', 'UNIX_TIMESTAMP()')
            ->where('id = :id AND timeUnlock IS NULL', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the track'));

        if ($this->db->runQuery($queryData)->getAffectedNumRows() > 0) {
            return 1;
        }

        $unlocked = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(['id'])
            ->where('id = :id AND timeUnlock IS NOT NULL', ['id' => $id]);

        return $this->db->runQuery(QueryData::build($unlocked))->getNumRows();
    }

    /**
     * Clears tracks
     *
     * @return bool con el resultado
     * @throws QueryException
     * @throws ConstraintException
     */
    public function clear(): bool
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(self::TABLE);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while clearing the tracks out'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() > 0;
    }

    /**
     * Devuelve los tracks de un cliente desde un tiempo y origen determinados
     *
     * @param TrackModel $track
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getTracksForClientFromTime(TrackModel $track): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(TrackModel::getCols(self::COMPUTED_FIELDS))
            ->where('time >= :time AND (ipv4 = :ipv4 OR ipv6 = :ipv6) AND source = :source AND timeUnlock IS NULL')
            ->bindValues([
                             'time' => $track->getTime(),
                             'ipv4' => $track->getIpv4(),
                             'ipv6' => $track->getIpv6(),
                             'source' => $track->getSource()
                         ]);

        $queryData = QueryData::buildWithMapper($query, TrackModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     * @param int $time
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData, int $time): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(TrackModel::getCols(self::COMPUTED_FIELDS))
            ->cols([
                       'FROM_UNIXTIME(time)' => 'dateTime',
                       'FROM_UNIXTIME(timeUnlock)' => 'dateTimeUnlock',
                       sprintf('IF(time >= %d AND timeUnlock IS NULL, 1, 0)', $time) => 'tracked'
                   ])
            ->orderBy(['time DESC'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if (!empty($itemSearchData->getSeachString())) {
            $query->where('source LIKE :source');

            $search = '%' . $itemSearchData->getSeachString() . '%';

            $query->bindValues(['source' => $search]);
        }

        $queryData = QueryData::build($query)->setMapClassName(TrackModel::class);

        return $this->db->runQuery($queryData, true);
    }

    /**
     * Counts unlocked tracks for a user and source from a given UNIX timestamp
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function countForUserAndSourceFromTime(int $userId, string $source, int $time): int
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(['COUNT(*)' => 'num'])
            ->where('userId = :userId AND source = :source AND time >= :time AND timeUnlock IS NULL')
            ->bindValues([
                'userId' => $userId,
                'source' => $source,
                'time' => $time,
            ]);

        $result = $this->db->runQuery(QueryData::build($query));

        if ($result->getNumRows() === 0) {
            return 0;
        }

        $data = $result->getData();

        return (int)($data->num ?? 0);
    }
}
