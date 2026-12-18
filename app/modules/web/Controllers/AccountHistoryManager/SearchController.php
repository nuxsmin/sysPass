<?php
/*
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

namespace SP\Modules\Web\Controllers\AccountHistoryManager;

use SP\Domain\Account\Ports\AccountHistoryService;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Presenters\Helpers\Grid\AccountHistoryGrid;
use SP\Modules\Web\Controllers\SearchGridControllerBase;
use SP\Modules\Web\Mvc\Controller\ItemTrait;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

/**
 * Class SearchController
 *
 * @package SP\Modules\Web\Controllers
 */
final class SearchController extends SearchGridControllerBase
{
    use ItemTrait;

    /**
     * @throws AuthException
     * @throws SessionTimeout
     */
    public function __construct(
        WebControllerHelper                    $webControllerHelper,
        private readonly AccountHistoryService $accountHistoryService,
        private readonly AccountHistoryGrid    $accountHistoryGrid
    ) {
        parent::__construct($webControllerHelper);

        $this->checkLoggedIn();
    }

    /**
     * getSearchGrid
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getSearchGrid(): DataGridInterface
    {
        $itemSearchData = $this->getSearchData($this->configData->getAccountCount(), $this->request);
        $result = $this->accountHistoryService->search($itemSearchData);
        $totalRows = $result->getTotalNumRows();
        $start = $itemSearchData->getLimitStart();
        $count = $itemSearchData->getLimitCount();

        if ($start > 0 && $start >= $totalRows) {
            $lastStart = $totalRows > 0 && $count > 0 ? intdiv($totalRows - 1, $count) * $count : 0;
            $itemSearchData = new ItemSearchDto($itemSearchData->getSeachString(), $lastStart, $count);
            $result = $this->accountHistoryService->search($itemSearchData);
        }

        return $this->accountHistoryGrid->updatePager(
            $this->accountHistoryGrid->getGrid($result),
            $itemSearchData
        );
    }

    protected function getAclAction(): int
    {
        return AclActionsInterface::ACCOUNTMGR_HISTORY_SEARCH;
    }
}
