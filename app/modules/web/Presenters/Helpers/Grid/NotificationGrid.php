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

namespace SP\Modules\Web\Presenters\Helpers\Grid;

use SP\Domain\Common\Adapters\Date;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGrid;
use SP\Modules\Web\Html\DataGrid\DataGridData;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridHeader;
use SP\Modules\Web\Presenters\Helpers\NotificationDescription;
use SP\Modules\Web\Presenters\Helpers\NotificationMetadata;

use function SP\__;
use function SP\getElapsedTime;

/**
 * Class NotificationGrid
 *
 * @package SP\Modules\Web\Presenters\Helpers\Grid
 */
final class NotificationGrid extends GridBase
{
    private ?QueryResult $queryResult = null;

    /**
     * @param QueryResult $queryResult
     *
     * @return DataGridInterface
     */
    public function getGrid(QueryResult $queryResult): DataGridInterface
    {
        $this->queryResult = $queryResult;

        $grid = $this->getGridLayout();

        $searchAction = $this->getSearchAction();

        $grid->addDataAction($searchAction);
        $grid->setPager($this->getPager($searchAction));

        $isAdminApp = $this->context->getUserData()->isAdminApp;

        if ($isAdminApp) {
            $grid->addDataAction($this->getCreateAction());
        }

        $grid->addDataAction($this->getViewAction());
        $grid->addDataAction($this->getCheckAction());

        if ($isAdminApp) {
            $grid->addDataAction($this->getEditAction());
        }

        if ($this->acl->checkUserAccess(AclActionsInterface::NOTIFICATION_DISMISS)) {
            $grid->addDataAction($this->getDismissAction());
            $grid->addDataAction($this->getDismissAction(true), true);
        }
        if ($isAdminApp && $this->acl->checkUserAccess(AclActionsInterface::NOTIFICATION_DELETE)) {
            $grid->addDataAction($this->getDeleteAction());
            $grid->addDataAction($this->getDeleteAction(true), true);
        }

        $grid->setTime(round(getElapsedTime($this->queryTimeStart), 5));

        return $grid;
    }

    /**
     * @return DataGridInterface
     */
    protected function getGridLayout(): DataGridInterface
    {
        // Grid
        $dataGrid = new DataGrid($this->theme);
        $dataGrid->setId('tblNotifications');
        $dataGrid->setDataRowTemplate('datagrid-rows', 'grid');
        $dataGrid->setDataPagerTemplate('datagrid-nav-full', 'grid');
        $dataGrid->setHeader($this->getHeader());
        $dataGrid->setData($this->getData());
        $dataGrid->setTitle(__('Notifications'));
        $dataGrid->setTime(round(getElapsedTime($this->queryTimeStart), 5));

        return $dataGrid;
    }

    /**
     * @return DataGridHeader
     */
    protected function getHeader(): DataGridHeader
    {
        // Grid Header
        $gridHeader = new DataGridHeader();
        $gridHeader->addHeader(__('Date'));
        $gridHeader->addHeader(__('Type'));
        $gridHeader->addHeader(__('Component'));
        $gridHeader->addHeader(__('Description'));
        $gridHeader->addHeader(__('Status'));

        return $gridHeader;
    }

    /**
     * @return DataGridData
     * @throws SPException
     */
    protected function getData(): DataGridData
    {
        // Grid Data
        $gridData = new DataGridData();
        $gridData->setDataRowSourceId('id');
        $gridData->addDataRowSource(
            'date',
            false,
            function ($value) {
                return Date::getDateFromUnix($value);
            }
        );
        $gridData->addDataRowSource('type', filter: NotificationMetadata::text(...));
        $gridData->addDataRowSource('component', filter: NotificationMetadata::text(...));
        $gridData->addDataRowSource(
            'description',
            false,
            static fn(?string $value): string => NotificationDescription::text($value, summary: true)
        );
        $gridData->addDataRowSourceWithIcon(
            'checked',
            $this->icons->enabled()->mutate(title: __('Read'))
        );
        $gridData->addDataRowSourceWithIcon(
            'onlyAdmin',
            $this->icons->appAdmin()->mutate(
                title: __('Only Admins')
            )
        );
        $gridData->addDataRowSourceWithIcon(
            'sticky',
            $this->icons->group()->mutate(title: __('Cannot be dismissed'))
        );
        $gridData->setData($this->queryResult);

        return $gridData;
    }

    /**
     * @return DataGridActionSearch
     */
    private function getSearchAction(): DataGridActionSearch
    {
        // Grid Actions
        $gridActionSearch = new DataGridActionSearch();
        $gridActionSearch->setId(AclActionsInterface::NOTIFICATION_SEARCH);
        $gridActionSearch->setType(DataGridActionType::SEARCH_ITEM);
        $gridActionSearch->setName('frmSearchNotification');
        $gridActionSearch->setTitle(__('Search for Notification'));
        $gridActionSearch->setOnSubmitFunction('notification/search');
        $gridActionSearch->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION_SEARCH)
        );

        return $gridActionSearch;
    }

    /**
     * @return DataGridAction
     */
    private function getCreateAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::NOTIFICATION_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('New Notification'));
        $gridAction->setTitle(__('New Notification'));
        $gridAction->setIcon($this->icons->add());
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('notification/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION_CREATE)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getViewAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::NOTIFICATION_VIEW);
        $gridAction->setType(DataGridActionType::VIEW_ITEM);
        $gridAction->setName(__('View Notification'));
        $gridAction->setTitle(__('View Notification'));
        $gridAction->setIcon($this->icons->view());
        $gridAction->setOnClickFunction('notification/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION_VIEW)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getCheckAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::NOTIFICATION_CHECK);
        $gridAction->setName(__('Checkout Notification'));
        $gridAction->setTitle(__('Checkout Notification'));
        $gridAction->setIcon($this->icons->enabled());
        $gridAction->setOnClickFunction('notification/check');
        $gridAction->setFilterRowSource('checked');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION_CHECK)
        );
        $gridAction->addData(
            'action-next',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getEditAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::NOTIFICATION_EDIT);
        $gridAction->setName(__('Edit Notification'));
        $gridAction->setTitle(__('Edit Notification'));
        $gridAction->setIcon($this->icons->edit());
        $gridAction->setOnClickFunction('notification/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::NOTIFICATION_EDIT)
        );

        return $gridAction;
    }

    private function getDismissAction(bool $selection = false): DataGridAction
    {
        $label = $selection ? __('Dismiss selected for me') : __('Dismiss for me');
        $message = $selection
            ? __('Dismiss the selected notifications only for you? Notifications that cannot be dismissed will stay in your list.')
            : __('Dismiss this notification only for you?');
        $action = $this->getRemovalAction(AclActionsInterface::NOTIFICATION_DISMISS, $label, $message, $selection);
        $action->setIcon($this->icons->clear());
        $action->setOnClickFunction('notification/dismiss');
        $action->setFilterRowSource('sticky');

        return $action;
    }

    private function getDeleteAction(bool $selection = false): DataGridAction
    {
        $label = $selection ? __('Remove selected for everyone') : __('Remove for everyone');
        $message = $selection
            ? __('Remove the selected notifications for all recipients?')
            : __('Remove this notification for all recipients?');
        $action = $this->getRemovalAction(AclActionsInterface::NOTIFICATION_DELETE, $label, $message, $selection);
        $action->setType(DataGridActionType::DELETE_ITEM);
        $action->setIcon($this->icons->delete());
        $action->setOnClickFunction('notification/delete');

        return $action;
    }

    private function getRemovalAction(int $id, string $label, string $message, bool $selection): DataGridAction
    {
        $action = new DataGridAction();
        $action->setId($id);
        $action->setName($label);
        $action->setTitle($label);
        $action->setIsSelection($selection);
        $action->addData('action-route', $this->acl->getRouteFor($id));
        $action->addData('confirm', htmlspecialchars($message, ENT_QUOTES));

        return $action;
    }
}
