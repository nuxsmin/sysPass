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

namespace SP\Modules\Web\Controllers\Notification;

use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Notification\UseCases\Dtos\SearchNotificationsCommand;
use SP\Domain\Notification\UseCases\SearchNotificationsUseCase;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Presenters\Helpers\Grid\NotificationGrid;
use SP\Modules\Web\Mvc\Controller\ItemTrait;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;

/**
 * Class SearchController
 */
final class SearchController extends ControllerBase
{
    use ItemTrait;

    public function __construct(
        WebControllerHelper $webControllerHelper,
        private readonly SearchNotificationsUseCase $searchNotificationsUseCase,
        private readonly NotificationGrid $notificationGrid
    ) {
        parent::__construct($webControllerHelper);

        $this->checkLoggedIn();
    }

    #[Action(ResponseType::JSON)]
    public function searchAction(): ActionResponse
    {
        if (!$this->acl->checkUserAccess(AclActionsInterface::NOTIFICATION_SEARCH)) {
            return ActionResponse::error(__u('You don\'t have permission to do this operation'));
        }

        $this->view->addTemplate('datagrid-table', 'grid');
        $grid = $this->getSearchGrid();
        $this->view->assign('data', $grid);

        return ActionResponse::ok('', ['html' => $this->render(), 'start' => $grid->getPager()->getLimitStart()]);
    }

    private function getSearchGrid(): \SP\Modules\Web\Html\DataGrid\DataGridInterface
    {
        $itemSearchData = $this->getSearchData(
            $this->configData->getAccountCount(),
            $this->request
        );

        $result = $this->searchNotificationsUseCase->execute(new SearchNotificationsCommand($itemSearchData));

        $this->view->assign('notificationEmpty', $result->total === 0);
        $this->view->assign('notificationFiltered', trim((string)$itemSearchData->getSeachString()) !== '');

        return $this->notificationGrid->updatePager(
            $this->notificationGrid->getGrid(
                \SP\Domain\Database\Dtos\QueryResult::withTotalNumRows($result->notifications, $result->total)
            ),
            new ItemSearchDto($itemSearchData->getSeachString(), $result->start, $itemSearchData->getLimitCount())
        );
    }
}
