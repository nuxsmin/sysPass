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

use SP\Core\Context\Session;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Modules\Web\Controllers\Login\TotpManagementOptions;
use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGridData;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\DataGridTab;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridHeader;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__;
use function SP\getElapsedTime;

/**
 * Class UserGrid
 *
 * @package SP\Modules\Web\Presenters\Helpers\Grid
 */
final class UserGrid extends GridBase
{
    private ?QueryResult $queryResult = null;

    public function __construct(
        ConfigFileService $config,
        Context $context,
        EventDispatcherInterface $eventDispatcher,
        TemplateInterface $template,
        RequestService $request,
        AclInterface $acl,
        ThemeInterface $theme,
        private readonly TotpManagementOptions $management,
        private readonly TotpRecoveryService $totp,
        private readonly TotpPolicyRepository $totpPolicy,
    ) {
        parent::__construct($config, $context, $eventDispatcher, $template, $request, $acl, $theme);
    }

    /**
     * @param QueryResult $queryResult
     *
     * @return DataGridInterface
     * @throws SPException
     */
    public function getGrid(QueryResult $queryResult): DataGridInterface
    {
        $this->queryResult = $queryResult;

        $grid = $this->getGridLayout();

        $searchAction = $this->getSearchAction();

        $grid->addDataAction($searchAction);
        $grid->setPager($this->getPager($searchAction));

        $grid->addDataAction($this->getCreateAction());
        $grid->addDataAction($this->getViewAction());
        $grid->addDataAction($this->getEditAction());
        $grid->addDataAction($this->getEditPassAction());
        $grid->addDataAction($this->getDeleteAction());
        $grid->addDataAction(
            $this->getDeleteAction()
                 ->setName(__('Delete Selected'))
                 ->setTitle(__('Delete Selected'))
                 ->setIsSelection(true),
            true
        );

        $grid->setTime(round(getElapsedTime($this->queryTimeStart), 5));

        return $grid;
    }

    /**
     * @return DataGridInterface
     * @throws SPException
     */
    protected function getGridLayout(): DataGridInterface
    {
        // Grid
        $gridTab = new DataGridTab($this->theme);
        $gridTab->setId('tblUsers');
        $gridTab->setDataRowTemplate('datagrid-rows', 'grid');
        $gridTab->setDataPagerTemplate('datagrid-nav-full', 'grid');
        $header = $this->getHeader();
        $session = $this->context;
        $csrf = $session instanceof Session ? $this->management->administratorCsrf($session) : null;
        if ($csrf !== null) {
            $gridTab->setBeforeTableTemplate('user-totp-progress', 'grid');
            $header->addHeader(__('2FA'));
            $gridTab->setRowAdditionTemplate(DataGridInterface::ROW_SLOT_STATUS, 'user-totp-status', 'grid');
            $gridTab->setRowAdditionTemplate(DataGridInterface::ROW_SLOT_ACTIONS, 'user-totp-actions', 'grid');
        }
        $gridTab->setHeader($header);
        $gridTab->setData($this->getData($csrf));
        $gridTab->setTitle(__('Users'));

        return $gridTab;
    }

    /**
     * @return DataGridHeader
     */
    protected function getHeader(): DataGridHeader
    {
        // Grid Header
        $gridHeader = new DataGridHeader();
        $gridHeader->addHeader(__('Name'));
        $gridHeader->addHeader(__('Login'));
        $gridHeader->addHeader(__('Profile'));
        $gridHeader->addHeader(__('Group'));
        $gridHeader->addHeader(__('Properties'));

        return $gridHeader;
    }

    /**
     * @throws SPException
     */
    protected function getData(?string $csrf = null): DataGridData
    {
        $session = $this->context;
        $gridData = new DataGridData();
        if ($session instanceof Session && $csrf !== null) {
            $actorId = $session->getUserData()->id;
            $disableCsrf = $session->initializeTotpDisableCsrf();
            $mandatory = $this->totpPolicy->isMandatory();
            foreach ($this->queryResult->getDataAsArray() as $user) {
                $status = $this->totpStatus($user->id);
                $gridData->setRowAddition($user->id, DataGridInterface::ROW_SLOT_STATUS, [
                    'status' => $status,
                    'label' => match ($status) {
                        'active' => __('Enabled'),
                        'inactive', 'unenrolled' => __('Disabled'),
                        'pending' => __('Setup pending'),
                        default => __('Unavailable'),
                    },
                ]);

                $disabled = method_exists($user, 'isDisabled') ? (bool)$user->isDisabled() : (bool)$user->isDisabled;
                if ((int)$user->id !== $actorId) {
                    $actions = $this->getTotpActions($user->login, $status, $csrf, $disableCsrf, $disabled, $mandatory);
                    if ($actions !== null) {
                        $gridData->setRowAddition(
                            $user->id,
                            DataGridInterface::ROW_SLOT_ACTIONS,
                            $actions
                        );
                    }
                }
            }
        }

        $gridData->setDataRowSourceId('id');
        $gridData->addDataRowSource('name');
        $gridData->addDataRowSource('login');
        $gridData->addDataRowSource('userProfileName');
        $gridData->addDataRowSource('userGroupName');
        $gridData->addDataRowSourceWithIcon(
            'isAdminApp',
            $this->icons->appAdmin()
        );
        $gridData->addDataRowSourceWithIcon(
            'isAdminAcc',
            $this->icons->accAdmin()
        );
        $gridData->addDataRowSourceWithIcon(
            'isLdap',
            $this->icons->ldapUser()
        );
        $gridData->addDataRowSourceWithIcon(
            'isDisabled',
            $this->icons->disabled()
        );
        $gridData->setData($this->queryResult);

        return $gridData;
    }

    /** @return array<string, mixed>|null */
    private function getTotpActions(
        string $login,
        string $status,
        string $csrf,
        string $disableCsrf,
        bool $disabled,
        bool $mandatory,
    ): ?array {
        $actions = [];
        if ($status === 'active') {
            if (!$disabled && !$mandatory) {
                $actions[] = [
                    'name' => 'disable-user',
                    'label' => __('Disable authenticator'),
                    'confirmLabel' => __('Disable authenticator'),
                    'confirm' => sprintf(__('The authenticator and recovery codes for %s will stop working. Their web sessions will end, and they can sign in without an authenticator. Confirm only after verifying the user’s identity.'), $login),
                    'success' => sprintf(__('Authenticator disabled for %s.'), $login),
                ];
            }
            $actions[] = [
                'name' => 'revoke-codes',
                'label' => __('Revoke recovery codes'),
                'confirmLabel' => __('Revoke codes'),
                'confirm' => sprintf(__('Existing recovery codes for %s will stop working. Their authenticator will remain active. They can generate replacement codes in Security after signing in with their authenticator.'), $login),
                'success' => sprintf(__('Recovery codes revoked for %s.'), $login),
            ];
        }
        if ($status === 'active' || $status === 'inactive') {
            $actions[] = [
                'name' => 'reset-user',
                'label' => __('Reset authenticator'),
                'confirmLabel' => __('Reset authenticator'),
                'confirm' => sprintf(__('The authenticator and recovery codes for %s will stop working. Their existing web sessions will end, and they must set up an authenticator at their next sign-in.'), $login),
                'success' => sprintf(__('Authenticator reset for %s.'), $login),
            ];
        } elseif ($status === 'unenrolled' && !$disabled && !$mandatory) {
            $actions[] = [
                'name' => 'require-user',
                'label' => __('Require authenticator'),
                'confirmLabel' => __('Require authenticator'),
                'confirm' => sprintf(__('Existing web sessions for %s will end, and they must set up an authenticator at their next sign-in.'), $login),
                'success' => sprintf(__('Authenticator setup required for %s.'), $login),
            ];
        }

        if ($actions === []) {
            return null;
        }

        return [
            'icon' => 'more_horiz',
            'title' => __('Security actions'),
            'label' => sprintf(__('Security actions for %s'), $login),
            'pending' => __('Updating authenticator recovery…'),
            'setupPending' => __('Setup pending'),
            'cancel' => __('Cancel'),
            'failure' => __('The update could not be confirmed. Refresh the Users results and try again.'),
            'csrf' => $csrf,
            'disableCsrf' => $disableCsrf,
            'login' => $login,
            'actions' => $actions,
        ];
    }

    private function totpStatus(int $userId): string
    {
        try {
            if ($this->totp->resetMarker($userId) !== null) {
                return 'pending';
            }
            if (!$this->totp->hasEnrollment($userId)) {
                return 'unenrolled';
            }

            return $this->totp->hasActiveEnrollment($userId) ? 'active' : 'inactive';
        } catch (SPException) {
            return 'unavailable';
        }
    }

    /**
     * @return DataGridActionSearch
     */
    private function getSearchAction(): DataGridActionSearch
    {
        // Grid Actions
        $gridActionSearch = new DataGridActionSearch();
        $gridActionSearch->setId(AclActionsInterface::USER_SEARCH);
        $gridActionSearch->setType(DataGridActionType::SEARCH_ITEM);
        $gridActionSearch->setName('frmSearchUser');
        $gridActionSearch->setTitle(__('Search for User'));
        $gridActionSearch->setOnSubmitFunction('appMgmt/search');
        $gridActionSearch->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_SEARCH)
        );

        return $gridActionSearch;
    }

    /**
     * @return DataGridAction
     */
    private function getCreateAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::USER_CREATE);
        $gridAction->setType(DataGridActionType::MENUBAR_ITEM);
        $gridAction->setName(__('New User'));
        $gridAction->setTitle(__('New User'));
        $gridAction->setIcon($this->icons->add());
        $gridAction->setSkip(true);
        $gridAction->setOnClickFunction('appMgmt/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_CREATE)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getViewAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::USER_VIEW);
        $gridAction->setType(DataGridActionType::VIEW_ITEM);
        $gridAction->setName(__('View User Details'));
        $gridAction->setTitle(__('View User Details'));
        $gridAction->setIcon($this->icons->view());
        $gridAction->setOnClickFunction('appMgmt/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_VIEW)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getEditAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::USER_EDIT);
        $gridAction->setType(DataGridActionType::EDIT_ITEM);
        $gridAction->setName(__('Edit User'));
        $gridAction->setTitle(__('Edit User'));
        $gridAction->setIcon($this->icons->edit());
        $gridAction->setOnClickFunction('appMgmt/show');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_EDIT)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getEditPassAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::USER_EDIT_PASS);
        $gridAction->setType(DataGridActionType::EDIT_ITEM);
        $gridAction->setName(__('Change User\'s Password'));
        $gridAction->setTitle(__('Change User\'s Password'));
        $gridAction->setIcon($this->icons->editPass());
        $gridAction->setOnClickFunction('appMgmt/show');
        $gridAction->setFilterRowSource('isLdap');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_EDIT_PASS)
        );

        return $gridAction;
    }

    /**
     * @return DataGridAction
     */
    private function getDeleteAction(): DataGridAction
    {
        $gridAction = new DataGridAction();
        $gridAction->setId(AclActionsInterface::USER_DELETE);
        $gridAction->setType(DataGridActionType::DELETE_ITEM);
        $gridAction->setName(__('Delete User'));
        $gridAction->setTitle(__('Delete User'));
        $gridAction->setIcon($this->icons->delete());
        $gridAction->setOnClickFunction('appMgmt/delete');
        $gridAction->addData(
            'action-route',
            $this->acl->getRouteFor(AclActionsInterface::USER_DELETE)
        );

        return $gridAction;
    }
}
