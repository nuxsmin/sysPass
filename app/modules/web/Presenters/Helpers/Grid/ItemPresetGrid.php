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

use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGridData;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\DataGridTab;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridHeader;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__;
use function SP\__u;
use function SP\getElapsedTime;

/**
 * Class AccountDefaultPermissionGrid
 *
 * @package SP\Modules\Web\Presenters\Helpers\Grid
 */
final class ItemPresetGrid extends GridBase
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

        $grid->addDataAction($this->getCreatePermissionAction(), true);
        $grid->addDataAction($this->getCreatePrivateAction(), true);
        $grid->addDataAction($this->getCreateSessionTimeoutAction(), true);
        $grid->addDataAction($this->getCreateAccountPasswordAction(), true);
        $grid->addDataAction($this->getEditAction());
        $grid->addDataAction($this->getDeleteAction());
        $grid->addDataAction(
            $this->getDeleteAction()
                 ->setTitle(__('Delete Selected'))
                 ->setName(__('Delete Selected'))
                 ->setIsSelection(true),
            true
        );

        $grid->setTime(round(getElapsedTime($this->queryTimeStart), 5));

        return $grid;
    }

    protected function getGridLayout(): DataGridInterface
    {
        // Grid
        $gridTab = new DataGridTab($this->theme);
        $gridTab->setId('tblItemPreset');
        $gridTab->setDataRowTemplate('datagrid-rows', 'grid');
        $gridTab->setDataPagerTemplate('datagrid-nav-full', 'grid');
        $gridTab->setHeader($this->getHeader());
        $gridTab->setData($this->getData());
        $gridTab->setTitle(__('Preset Values'));

        return $gridTab;
    }

    protected function getHeader(): DataGridHeader
    {
        // Grid Header
        $gridHeader = new DataGridHeader();
        $gridHeader->addHeader(__('Type'));
        $gridHeader->addHeader(__('User'));
        $gridHeader->addHeader(__('Group'));
        $gridHeader->addHeader(__('Profile'));
        $gridHeader->addHeader(__('Priority'));
        $gridHeader->addHeader(__('Forced'));

        return $gridHeader;
    }

    /**
     * @throws SPException
     */
    protected function getData(): DataGridData
    {
        // Grid Data
        $gridData = new DataGridData();
        $gridData->setDataRowSourceId('id');
        $gridData->addDataRowSource('type');
        $gridData->addDataRowSource('userName');
        $gridData->addDataRowSource('userGroupName');
        $gridData->addDataRowSource('userProfileName');
        $gridData->addDataRowSource('priority');
        $gridData->addDataRowSourceWithIcon('fixed', $this->icons->enabled()->mutate(title: __u('Yes')));
        $gridData->addDataRowSourceWithIcon('fixed', $this->icons->optional()->mutate(icon: 'remove', class: 'sp-color-text--muted', title: __u('No')), 0);
        $gridData->setData($this->queryResult);

        return $gridData;
    }

    private function getSearchAction(): DataGridActionSearch
    {
        // Grid Actions
        $gridActionSearch = new DataGridActionSearch();
        $gridActionSearch->setId(AclActionsInterface::ITEMPRESET_SEARCH);
        $gridActionSearch->setType(DataGridActionType::SEARCH_ITEM);
        $gridActionSearch->setName('frmSearchItemPreset');
        $gridActionSearch->setTitle(__('Search for Value'));
        $gridActionSearch->setOnSubmitFunction('appMgmt/search');
        $gridActionSearch->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_SEARCH)
        );

        return $gridActionSearch;
    }

    private function getCreatePermissionAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('Permission Preset'));
        $gridAction->setTitle(__('New Permission Preset'));

        $icon = clone $this->icons->add();

        $gridAction->setIcon($icon->mutate('add_circle'));
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('appMgmt/show');

        $route = $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_CREATE) . '/' .
                 ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION;

        $gridAction->addData('action-route', $route);

        return $gridAction;
    }

    private function getCreatePrivateAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('Private Account Preset'));
        $gridAction->setTitle(__('New Private Account Preset'));

        $icon = clone $this->icons->add();

        $gridAction->setIcon($icon->mutate('add_circle'));
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('appMgmt/show');

        $route = $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_CREATE) . '/' .
                 ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE;

        $gridAction->addData('action-route', $route);

        return $gridAction;
    }

    private function getCreateSessionTimeoutAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('Session Timeout Preset'));
        $gridAction->setTitle(__('New Session Timeout Preset'));

        $icon = clone $this->icons->add();

        $gridAction->setIcon($icon->mutate('add_circle'));
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('appMgmt/show');

        $route = $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_CREATE) . '/' .
                 ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;

        $gridAction->addData('action-route', $route);

        return $gridAction;
    }

    private function getCreateAccountPasswordAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('Account Password Preset'));
        $gridAction->setTitle(__('New Account Password Preset'));

        $icon = clone $this->icons->add();

        $gridAction->setIcon($icon->mutate('add_circle'));
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('appMgmt/show');

        $route = $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_CREATE) . '/' .
                 ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD;

        $gridAction->addData('action-route', $route);

        return $gridAction;
    }

    private function getEditAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_EDIT);
        $gridAction->setType(DataGridActionType::EDIT_ITEM);
        $gridAction->setName(__('Edit Value'));
        $gridAction->setTitle(__('Edit Value'));
        $gridAction->setIcon($this->icons->edit());
        $gridAction->setOnClickFunction('appMgmt/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_EDIT)
        );

        return $gridAction;
    }

    private function getDeleteAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::ITEMPRESET_DELETE);
        $gridAction->setType(DataGridActionType::DELETE_ITEM);
        $gridAction->setName(__('Delete Value'));
        $gridAction->setTitle(__('Delete Value'));
        $gridAction->setIcon($this->icons->delete());
        $gridAction->setOnClickFunction('appMgmt/delete');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::ITEMPRESET_DELETE)
        );

        return $gridAction;
    }
}
