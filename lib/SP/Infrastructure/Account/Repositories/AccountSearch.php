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

namespace SP\Infrastructure\Account\Repositories;

use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\QueryFactory;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Account\Models\AccountSearchView as AccountSearchViewModel;
use SP\Domain\Account\Ports\AccountFilterBuilder;
use SP\Domain\Account\Ports\AccountSearchConstants;
use SP\Domain\Account\Ports\AccountSearchRepository;
use SP\Domain\Common\Providers\Filter;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Infrastructure\Common\Repositories\BaseRepository;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;

/**
 * Class AccountSearch
 */
final class AccountSearch extends BaseRepository implements AccountSearchRepository
{
    private readonly SelectInterface $query;
    private bool $isGlobalDiscovery = false;
    private bool $hiddenFilterApplied = false;

    public function __construct(
        DatabaseInterface        $database,
        Context                  $session,
        EventDispatcherInterface $eventDispatcher,
        QueryFactory             $queryFactory,
        private readonly AccountFilterBuilder $accountFilterUser
    ) {
        parent::__construct($database, $session, $eventDispatcher, $queryFactory);

        $this->initQuery();
    }

    /**
     * @return void
     */
    private function initQuery(): void
    {
        $cols = [
            'id',
            'clientId',
            'categoryId',
            'name',
            'login',
            'url',
            'notes',
            'userId',
            'userGroupId',
            'otherUserEdit',
            'otherUserGroupEdit',
            'isPrivate',
            'isPrivateGroup',
            'passDate',
            'passDateChange',
            'parentId',
            'countView',
            'dateEdit',
            'userName',
            'userLogin',
            'userGroupName',
            'categoryName',
            'clientName',
            'num_files',
            'publicLinkHash',
            'publicLinkDateExpire',
            'publicLinkTotalCountViews',
        ];
        $this->query = $this->queryFactory
            ->newSelect()
            ->cols(array_map(static fn(string $col) => sprintf('Account.%s', $col), $cols))
            ->from(sprintf('%s AS Account', AccountSearchViewModel::TABLE))
            ->distinct();
    }

    /**
     * Obtener las cuentas de una búsqueda.
     *
     * @param AccountSearchFilterDto $accountSearchFilter
     *
     * @template T of AccountSearchViewModel
     * @return QueryResult<T>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByFilter(AccountSearchFilterDto $accountSearchFilter): QueryResult
    {
        $this->isGlobalDiscovery = $this->accountFilterUser->isGlobalDiscoveryActive(
            $accountSearchFilter->getGlobalSearch()
        );

        $this->accountFilterUser->buildFilter($accountSearchFilter->getGlobalSearch(), $this->query);

        if ($this->isGlobalDiscovery
            && ($this->hiddenFilterApplied
                || $accountSearchFilter->hasTags()
                || $accountSearchFilter->isSearchFavorites())
        ) {
            $visibility = $this->accountFilterUser->buildVisibilityPredicate('visFilter');
            if (!empty($visibility['sql'])) {
                $this->query->where($visibility['sql'], $visibility['bindValues']);
            }
        }

        $this->filterByText($accountSearchFilter);

        if (AccountSearchConstants::FILTER_CHAIN_OR === $accountSearchFilter->getFilterOperator()) {
            $this->filterByCategoryOrClient($accountSearchFilter);
        } else {
            $this->filterByCategory($accountSearchFilter);
            $this->filterByClient($accountSearchFilter);
        }

        $this->filterByFavorite($accountSearchFilter);
        $this->filterByTags($accountSearchFilter);
        $this->setOrder($accountSearchFilter);

        if ($accountSearchFilter->getLimitCount() > 0) {
            $this->query->limit($accountSearchFilter->getLimitCount());
            $this->query->offset($accountSearchFilter->getLimitStart());
        }

        return $this->db->runQuery(
            QueryData::build($this->query)->setMapClassName(AccountSearchViewModel::class),
            true
        );
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByText(AccountSearchFilterDto $accountSearchFilter): void
    {
        // Sets the search text depending on whether special search filters are being used
        $searchText = $accountSearchFilter->getCleanTxtSearch();

        if ($searchText !== null && $searchText !== '') {
            $searchTextLike = '%' . $searchText . '%';

            if ($this->isGlobalDiscovery) {
                $visibility = $this->accountFilterUser->buildVisibilityPredicate('visTxt');
                if (!empty($visibility['sql'])) {
                    $this->query->where(
                        sprintf(
                            '(Account.name LIKE :txtName OR (%s AND (Account.login LIKE :txtLogin OR Account.url LIKE :txtUrl OR Account.notes LIKE :txtNotes)))',
                            $visibility['sql']
                        ),
                        array_merge(
                            [
                                'txtName' => $searchTextLike,
                                'txtLogin' => $searchTextLike,
                                'txtUrl' => $searchTextLike,
                                'txtNotes' => $searchTextLike,
                            ],
                            $visibility['bindValues']
                        )
                    );

                    return;
                }
            }

            $this->query
                ->where(
                    '(Account.name LIKE :txtName OR Account.login LIKE :txtLogin OR Account.url LIKE :txtUrl OR Account.notes LIKE :txtNotes)',
                    [
                        'txtName' => $searchTextLike,
                        'txtLogin' => $searchTextLike,
                        'txtUrl' => $searchTextLike,
                        'txtNotes' => $searchTextLike,
                    ]
                );
        }
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByCategory(AccountSearchFilterDto $accountSearchFilter): void
    {
        if ($accountSearchFilter->getCategoryId() !== null) {
            $this->query
                ->where(
                    'Account.categoryId = :categoryId',
                    [
                        'categoryId' => $accountSearchFilter->getCategoryId(),
                    ]
                );
        }
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByClient(AccountSearchFilterDto $accountSearchFilter): void
    {
        if ($accountSearchFilter->getClientId() !== null) {
            $this->query
                ->where(
                    'Account.clientId = :clientId',
                    [
                        'clientId' => $accountSearchFilter->getClientId(),
                    ]
                );
        }
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByCategoryOrClient(AccountSearchFilterDto $accountSearchFilter): void
    {
        $where = [];
        $bindValues = [];

        if ($accountSearchFilter->getCategoryId() !== null) {
            $where[] = 'Account.categoryId = :categoryId';
            $bindValues['categoryId'] = $accountSearchFilter->getCategoryId();
        }

        if ($accountSearchFilter->getClientId() !== null) {
            $where[] = 'Account.clientId = :clientId';
            $bindValues['clientId'] = $accountSearchFilter->getClientId();
        }

        if ($where !== []) {
            $this->query->where(sprintf('(%s)', implode(' OR ', $where)), $bindValues);
        }
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByFavorite(AccountSearchFilterDto $accountSearchFilter): void
    {
        if ($accountSearchFilter->isSearchFavorites() === true) {
            $this->query
                ->join(
                    'INNER',
                    'AccountToFavorite',
                    'AccountToFavorite.accountId = Account.id AND AccountToFavorite.userId = :favUserId',
                    [
                        'favUserId' => $this->context->getUserData()->id,
                    ]
                );
        }
    }

    /**
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return void
     */
    private function filterByTags(AccountSearchFilterDto $accountSearchFilter): void
    {
        if ($accountSearchFilter->hasTags()) {
            $this->query->join(
                'INNER',
                'AccountToTag',
                'AccountToTag.accountId = Account.id'
            );

            $tagPlaceholders = [];
            $tagBindValues = [];

            foreach (array_values($accountSearchFilter->getTagsId()) as $index => $tagId) {
                $placeholder = sprintf('tagId%d', $index);
                $tagPlaceholders[] = ':' . $placeholder;
                $tagBindValues[$placeholder] = $tagId;
            }

            $this->query
                ->where(
                    sprintf('AccountToTag.tagId IN (%s)', implode(', ', $tagPlaceholders)),
                    $tagBindValues
                );

            if (AccountSearchConstants::FILTER_CHAIN_AND === $accountSearchFilter->getFilterOperator()) {
                $this->query
                    ->groupBy(['Account.id'])
                    ->having(
                        sprintf(
                            'COUNT(DISTINCT AccountToTag.tagId) = %d',
                            count($accountSearchFilter->getTagsId())
                        )
                    );
            }
        }
    }

    /**
     * Devuelve la cadena de ordenación de la consulta
     */
    private function setOrder(AccountSearchFilterDto $filter): void
    {
        $orderKey = match ($filter->getSortKey()) {
            AccountSearchConstants::SORT_NAME => 'Account.name',
            AccountSearchConstants::SORT_CATEGORY => 'Account.categoryName',
            AccountSearchConstants::SORT_LOGIN => $this->isGlobalDiscovery ? 'Account.name' : 'Account.login',
            AccountSearchConstants::SORT_URL => $this->isGlobalDiscovery ? 'Account.name' : 'Account.url',
            AccountSearchConstants::SORT_CLIENT => 'Account.clientName',
            default => 'Account.clientName, Account.name',
        };

        if ($filter->isSortViews() && !$filter->getSortKey()) {
            $this->query->orderBy(['Account.countView DESC']);
        } else {
            $sortOrder = match ($filter->getSortOrder()) {
                AccountSearchConstants::SORT_DIR_ASC => 'ASC',
                AccountSearchConstants::SORT_DIR_DESC => 'DESC',
            };

            $this->query->orderBy([
                                      sprintf('%s %s', $orderKey, $sortOrder),
                                  ]);
        }
    }

    /**
     * @param int $userId
     * @param int $userGroupId
     *
     * @return SelectInterface
     */
    public function withFilterForUser(int $userId, int $userGroupId): SelectInterface
    {
        $this->hiddenFilterApplied = true;

        $where = [
            'Account.userId = :fUserOwnerId',
            'Account.userGroupId = :fUserGroupId',
            'Account.id IN (SELECT AccountToUser.accountId FROM AccountToUser WHERE AccountToUser.accountId = Account.id AND AccountToUser.userId = :fUserToAccId
                                    UNION
                                    SELECT AccountToUserGroup.accountId FROM AccountToUserGroup WHERE AccountToUserGroup.accountId = Account.id AND AccountToUserGroup.userGroupId = :fUserToGrpId)',
        ];

        return $this->query
            ->where(sprintf('(%s)', join(sprintf(' %s ', AccountSearchConstants::FILTER_CHAIN_OR), $where)))
            ->bindValues([
                             'fUserOwnerId' => $userId,
                             'fUserGroupId' => $userGroupId,
                             'fUserToAccId' => $userId,
                             'fUserToGrpId' => $userGroupId,
                         ]);
    }

    /**
     * @param int $userGroupId
     *
     * @return SelectInterface
     */
    public function withFilterForGroup(int $userGroupId): SelectInterface
    {
        $this->hiddenFilterApplied = true;

        return $this->query
            ->where(
                '(Account.userGroupId = :fGroupMainId OR Account.id IN (SELECT AccountToUserGroup.accountId FROM AccountToUserGroup WHERE AccountToUserGroup.accountId = Account.id AND AccountToUserGroup.userGroupId = :fGroupSecId))'
            )
            ->bindValues([
                             'fGroupMainId' => $userGroupId,
                             'fGroupSecId' => $userGroupId,
                         ]);
    }

    /**
     * @param string $userGroupName
     *
     * @return SelectInterface
     */
    public function withFilterForMainGroup(string $userGroupName): SelectInterface
    {
        $this->hiddenFilterApplied = true;
        $userGroupNameLike = '%' . Filter::safeSearchString($userGroupName) . '%';

        return $this->query
            ->where('Account.userGroupName LIKE :userGroupName')
            ->bindValues([
                             'userGroupName' => $userGroupNameLike,
                         ]);
    }

    /**
     * @param string $owner
     *
     * @return SelectInterface
     */
    public function withFilterForOwner(string $owner): SelectInterface
    {
        $this->hiddenFilterApplied = true;
        $ownerLike = '%' . Filter::safeSearchString($owner) . '%';

        return $this->query
            ->where('(Account.userLogin LIKE :userLogin OR Account.userName LIKE :userName)')
            ->bindValues([
                             'userLogin' => $ownerLike,
                             'userName' => $ownerLike,
                         ]);
    }

    /**
     * @param string $fileName
     *
     * @return SelectInterface
     */
    public function withFilterForFile(string $fileName): SelectInterface
    {
        $this->hiddenFilterApplied = true;
        $fileNameLike = '%' . Filter::safeSearchString($fileName) . '%';

        return $this->query
            ->where(
                '(Account.id IN (SELECT AccountFile.accountId FROM AccountFile WHERE AccountFile.name LIKE :fileName))'
            )
            ->bindValues([
                             'fileName' => $fileNameLike,
                         ]);
    }

    /**
     * @param int $accountId
     *
     * @return SelectInterface
     */
    public function withFilterForAccountId(int $accountId): SelectInterface
    {
        $this->hiddenFilterApplied = true;

        return $this->query
            ->where('Account.id = :accountId')
            ->bindValues([
                             'accountId' => $accountId,
                         ]);
    }

    /**
     * @param string $clientName
     *
     * @return SelectInterface
     */
    public function withFilterForClient(string $clientName): SelectInterface
    {
        $clientNameLike = '%' . Filter::safeSearchString($clientName) . '%';

        return $this->query
            ->where('Account.clientName LIKE :clientName')
            ->bindValues([
                             'clientName' => $clientNameLike,
                         ]);
    }

    /**
     * @param string $categoryName
     *
     * @return SelectInterface
     */
    public function withFilterForCategory(string $categoryName): SelectInterface
    {
        $categoryNameLike = '%' . Filter::safeSearchString($categoryName) . '%';

        return $this->query
            ->where('Account.categoryName LIKE :categoryName')
            ->bindValues([
                             'categoryName' => $categoryNameLike,
                         ]);
    }

    /**
     * @param string $accountName
     *
     * @return SelectInterface
     */
    public function withFilterForAccountNameRegex(string $accountName): SelectInterface
    {
        return $this->query
            ->where('Account.name REGEXP :name')
            ->bindValues([
                             'name' => $accountName,
                         ]);
    }

    public function withFilterForIsExpired(): SelectInterface
    {
        $this->hiddenFilterApplied = true;

        return $this->query
            ->where('(Account.passDateChange > 0 AND UNIX_TIMESTAMP() > Account.passDateChange)');
    }

    public function withFilterForIsNotExpired(): SelectInterface
    {
        $this->hiddenFilterApplied = true;

        return $this->query
            ->where(
                '(Account.passDateChange = 0 OR Account.passDateChange IS NULL OR UNIX_TIMESTAMP() < Account.passDateChange)'
            );
    }

    /**
     * @param int $userId
     * @param int $userGroupId
     *
     * @return SelectInterface
     */
    public function withFilterForIsPrivate(int $userId, int $userGroupId): SelectInterface
    {
        return $this->query
            ->where(
                '((Account.isPrivate = 1 AND Account.userId = :userId) OR (Account.isPrivateGroup = 1 AND Account.userGroupId = :userGroupId))'
            )
            ->bindValues([
                             'userId' => $userId,
                             'userGroupId' => $userGroupId,
                         ]);
    }

    public function withFilterForIsNotPrivate(): SelectInterface
    {
        return $this->query
            ->where(
                '(Account.isPrivate = 0 OR Account.isPrivate IS NULL) AND (Account.isPrivateGroup = 0 OR Account.isPrivateGroup IS NULL)'
            );
    }
}
