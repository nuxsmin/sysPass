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

namespace SP\Infrastructure\Notification\Repositories;

use Aura\SqlQuery\Common\SelectInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Notification\Models\Notification as NotificationModel;
use SP\Domain\Notification\Ports\NotificationRepository;
use SP\Infrastructure\Common\Repositories\BaseRepository;
use SP\Infrastructure\Common\Repositories\Query;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Notification
 *
 * @template T of NotificationModel
 */
final class Notification extends BaseRepository implements NotificationRepository
{
    private const NOT_REMOVED = 'NOT EXISTS (SELECT 1 FROM NotificationRemoval WHERE notificationId = Notification.id)';

    /**
     * Creates an item
     *
     * @param NotificationModel $notification
     * @return QueryResult
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(NotificationModel $notification): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(NotificationModel::TABLE)
            ->cols($notification->toArray(null, ['id', 'date', 'checked']))
            ->set('date', 'UNIX_TIMESTAMP()');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while adding the notification'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates an item
     *
     * @param NotificationModel $notification
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(NotificationModel $notification): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(NotificationModel::TABLE)
            ->cols($notification->toArray(null, ['id', 'date', 'checked']))
            ->set('date', 'UNIX_TIMESTAMP()')
            ->where('id = :id', ['id' => $notification->getId()])
            ->where(self::NOT_REMOVED)
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the notification'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    public function dismiss(int $id): bool
    {
        $user = $this->context->getUserData();
        if ($user->id === null || $user->id < 1) {
            return false;
        }

        $query = Query::buildForMySQL(
            'INSERT INTO NotificationDismissal (notificationId, recipientId)
             SELECT id, :actor FROM Notification WHERE id = :id AND sticky = 0 AND '
                . self::audience((bool)$user->isAdminApp),
            ['actor' => $user->id, 'id' => $id, 'userId' => $user->id, 'dismissedBy' => $user->id]
        );

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows() === 1;
    }

    public function remove(int $id): bool
    {
        $user = $this->context->getUserData();
        if (!$user->isAdminApp || $user->id === null || $user->id < 1) {
            return false;
        }

        $query = Query::buildForMySQL(
            'INSERT INTO NotificationRemoval (notificationId, removedBy)
             SELECT id, :actor FROM Notification WHERE id = :id AND ' . self::audience(true),
            ['actor' => $user->id, 'id' => $id, 'userId' => $user->id, 'dismissedBy' => $user->id]
        );

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows() === 1;
    }

    /**
     * Returns the item for given id
     *
     * @param int $notificationId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $notificationId): QueryResult
    {
        $query = $this->forCurrentRecipient()
            ->where('id = :id', ['id' => $notificationId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, NotificationModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->forCurrentRecipient()
            ->orderBy(['id']);

        return $this->db->runQuery(QueryData::buildWithMapper($query, NotificationModel::class));
    }

    /**
     * Returns all the items for given ids
     *
     * @param array $notificationsId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByIdBatch(array $notificationsId): QueryResult
    {
        if (count($notificationsId) === 0) {
            /** @var QueryResult<T> $empty */
            $empty = new QueryResult();

            return $empty;
        }

        $query = $this->forCurrentRecipient()
            ->where('id IN (:ids)', ['ids' => $notificationsId]);

        $queryData = QueryData::buildWithMapper($query, NotificationModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     * @param int $userId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function searchForUserId(ItemSearchDto $itemSearchData, int $userId): QueryResult
    {
        $query = $this->getBaseSearch($itemSearchData, $userId, false);

        $queryData = QueryData::build($query)->setMapClassName(NotificationModel::class);

        return $this->db->runQuery($queryData, true);
    }

    private function getBaseSearch(ItemSearchDto $itemSearchData, int $userId, bool $admin): SelectInterface
    {
        $query = $this->forRecipient($userId, $admin)
            ->orderBy(['date DESC', 'id DESC'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if (!empty($itemSearchData->getSeachString())) {
            $query->where('(type LIKE :type OR component LIKE :component)');

            $search = '%' . $itemSearchData->getSeachString() . '%';

            $query->bindValues(['type' => $search, 'component' => $search]);
        }

        return $query;
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     * @param int $userId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function searchForAdmin(ItemSearchDto $itemSearchData, int $userId): QueryResult
    {
        $query = $this->getBaseSearch($itemSearchData, $userId, true);

        $queryData = QueryData::build($query)->setMapClassName(NotificationModel::class);

        return $this->db->runQuery($queryData, true);
    }

    /**
     * Marcar una notificación como leída
     *
     * @param int $id
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function setCheckedById(int $id): int
    {
        $user = $this->context->getUserData();
        if ($user->id === null || $user->id < 1) {
            return 0;
        }

        // Check eligibility in the write itself. FOUND_ROWS keeps retries successful.
        $query = Query::buildForMySQL(
            'INSERT INTO NotificationRead (notificationId, recipientId)
             SELECT id, :recipientId FROM Notification WHERE id = :id AND ' . self::audience((bool)$user->isAdminApp) . '
             ON DUPLICATE KEY UPDATE recipientId = NotificationRead.recipientId',
            ['recipientId' => $user->id, 'id' => $id, 'userId' => $user->id, 'dismissedBy' => $user->id]
        );

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the notification'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Devolver las notificaciones de un usuario para una fecha y componente determinados
     *
     * @param string $component
     * @param int $userId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getForUserIdByDate(string $component, int $userId): QueryResult
    {
        $query = $this->forRecipient($userId, false)
            ->where('userId IS NOT NULL AND component = :component AND (UNIX_TIMESTAMP() - date) <= 86400')
            ->bindValues(['component' => $component])
            ->orderBy(['id']);

        $queryData = QueryData::buildWithMapper($query, NotificationModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * @param int $userId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAllForUserId(int $userId): QueryResult
    {
        $query = $this->forRecipient($userId, false)
            ->orderBy(['date DESC']);

        $queryData = QueryData::buildWithMapper($query, NotificationModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * @param int $userId
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAllActiveForUserId(int $userId): QueryResult
    {
        return $this->activeForRecipient($userId, false);
    }

    /**
     * @param int $userId
     *
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAllActiveForAdmin(int $userId): QueryResult
    {
        return $this->activeForRecipient($userId, true);
    }

    /** @return QueryResult<T> */
    private function activeForRecipient(int $userId, bool $admin): QueryResult
    {
        $query = $this->forRecipient($userId, $admin)
            ->where('NotificationRead.notificationId IS NULL')
            ->orderBy(['date DESC']);

        $queryData = QueryData::buildWithMapper($query, NotificationModel::class);

        return $this->db->runQuery($queryData);
    }

    private static function audience(bool $admin): string
    {
        return self::NOT_REMOVED . ' AND (sticky = 1 OR NOT EXISTS (
            SELECT 1 FROM NotificationDismissal WHERE notificationId = Notification.id AND recipientId = :dismissedBy
        )) AND ' . ($admin
            ? '(userId = :userId OR (userId IS NULL AND (sticky = 1 OR onlyAdmin = 1)))'
            : '(onlyAdmin = 0 AND (userId = :userId OR (userId IS NULL AND sticky = 1)))');
    }

    private function forCurrentRecipient(): SelectInterface
    {
        $user = $this->context->getUserData();

        return $this->forRecipient((int)$user->id, (bool)$user->isAdminApp);
    }

    private function forRecipient(int $userId, bool $admin): SelectInterface
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(NotificationModel::TABLE)
            ->cols(NotificationModel::getCols(['checked']))
            ->cols(['(NotificationRead.notificationId IS NOT NULL) AS checked'])
            ->join('LEFT', 'NotificationRead', 'NotificationRead.notificationId = Notification.id AND recipientId = :recipientId')
            ->where(self::audience($admin))
            ->bindValues(['recipientId' => $userId, 'userId' => $userId, 'dismissedBy' => $userId]);

        return $userId > 0 ? $query : $query->where('1 = 0');
    }
}
