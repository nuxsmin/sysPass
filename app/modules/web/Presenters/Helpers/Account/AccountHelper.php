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

namespace SP\Modules\Web\Presenters\Helpers\Account;

use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\AccountHistoryService;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\PublicLinkService;
use SP\Domain\Category\Ports\CategoryService;
use SP\Domain\Client\Ports\ClientService;
use SP\Domain\Common\Providers\Link;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\UnauthorizedActionException;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\MasterPassService;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\ItemPreset\Models\AccountPermission as AccountPermissionPreset;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Domain\ItemPreset\Ports\ItemPresetService;
use SP\Domain\Tag\Ports\TagService;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Ports\UserGroupService;
use SP\Domain\User\Ports\UserService;
use SP\Domain\User\Services\UpdatedMasterPassException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Modules\Web\Mvc\Controller\ItemTrait;
use SP\Modules\Web\Mvc\View\Components\SelectItemAdapter;
use SP\Modules\Web\Mvc\View\TemplateInterface;

/**
 * Class AccountHelper
 *
 * @package SP\Modules\Web\Presenters\Helpers
 */
final class AccountHelper extends AccountHelperBase
{
    use ItemTrait;

    private MasterPassService  $masterPassService;
    private ?AccountPermission $accountPermission = null;
    private ?int               $accountId         = null;

    public function __construct(
        ConfigFileService $config,
        Context $context,
        EventDispatcherInterface $eventDispatcher,
        TemplateInterface                       $template,
        RequestService                          $request,
        AclInterface                            $acl,
        private readonly AccountService         $accountService,
        private readonly AccountHistoryService  $accountHistoryService,
        private readonly PublicLinkService      $publicLinkService,
        private readonly ItemPresetService      $itemPresetService,
        MasterPassService                       $masterPassService,
        AccountActionsHelper                    $accountActionsHelper,
        private readonly AccountAclService      $accountAclService,
        private readonly CategoryService        $categoryService,
        private readonly ClientService          $clientService,
        private readonly CustomFieldDataService $customFieldService,
        private readonly UserService            $userService,
        private readonly UserGroupService       $userGroupService,
        private readonly TagService             $tagService,
        private readonly UriContextInterface    $uriContext
    ) {
        parent::__construct($config, $context, $eventDispatcher, $template, $request, $acl, $accountActionsHelper, $masterPassService);

        $this->view->assign('changesHash', '');
        $this->view->assign('chkUserEdit', false);
        $this->view->assign('chkGroupEdit', false);
    }

    /**
     * Sets account's view variables
     *
     * @param AccountEnrichedDto $accountEnrichedDto
     * @throws AccountPermissionException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     * @throws ServiceException
     * @throws UnauthorizedActionException
     */
    public function setViewForAccount(AccountEnrichedDto $accountEnrichedDto): void
    {
        if (!$this->actionGranted) {
            throw new UnauthorizedActionException();
        }

        $this->accountId = $accountEnrichedDto->getAccountView()->getId();
        $this->accountPermission = $this->checkAccess($accountEnrichedDto);

        $accountData = $accountEnrichedDto->getAccountView();

        $accountActionsDto = new AccountActionsDto($this->accountId, null, $accountData->getParentId());

        $selectUsers = SelectItemAdapter::factory($this->userService->getAll());
        $selectUserGroups = SelectItemAdapter::factory($this->userGroupService->getAll());
        $selectTags = SelectItemAdapter::factory($this->tagService->getAll());

        $usersView = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUsers(),
                static fn($value) => (int)$value->isEdit === 0
            )
        );

        $usersEdit = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUsers(),
                static fn($value) => (int)$value->isEdit === 1
            )
        );

        $userGroupsView = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUserGroups(),
                static fn($value) => (int)$value->isEdit === 0
            )
        );

        $userGroupsEdit = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUserGroups(),
                static fn($value) => (int)$value->isEdit === 1
            )
        );

        // Selected options alone cannot distinguish an empty assignment from a missing principal.
        $this->view->assign('emptyAssignments', [
            'otherUsersView' => $usersView === [],
            'otherUsersEdit' => $usersEdit === [],
            'otherUserGroupsView' => $userGroupsView === [],
            'otherUserGroupsEdit' => $userGroupsEdit === [],
        ]);
        $this->view->assign('otherUsersView', $selectUsers->getItemsFromModelSelected($usersView));
        $this->view->assign('otherUsersEdit', $selectUsers->getItemsFromModelSelected($usersEdit));
        $this->view->assign('otherUserGroupsView', $selectUserGroups->getItemsFromModelSelected($userGroupsView));
        $this->view->assign('otherUserGroupsEdit', $selectUserGroups->getItemsFromModelSelected($userGroupsEdit));
        $this->view->assign('users', $selectUsers->getItemsFromModelSelected([$accountData->getUserId()]));
        $this->view->assign(
            'userGroups',
            $selectUserGroups->getItemsFromModelSelected([$accountData->getUserGroupId()])
        );
        $this->view->assign(
            'tags',
            $selectTags->getItemsFromModelSelected(
                SelectItemAdapter::getIdFromArrayOfObjects($accountEnrichedDto->getTags())
            )
        );
        $this->view->assign(
            'historyData',
            SelectItemAdapter::factory(
                AccountHistoryHelper::mapHistoryForDateSelect(
                    $this->accountHistoryService->getHistoryForAccount($this->accountId)
                )
            )
                             ->getItemsFromArray()
        );
        $this->view->assign('isModified', strtotime($accountData->getDateEdit() ?? '') !== false);
        $this->view->assign('maxFileSize', round($this->configData->getFilesAllowedSize() / 1024, 1));
        $this->view->assign('filesAllowedExts', implode(',', $this->configData->getFilesAllowedExts()));

        if ($this->configData->isPublinksEnabled() && $this->accountPermission->isShowLink()) {
            try {
                $publicLinkData = $this->publicLinkService->getHashForItem($this->accountId);
                $accountActionsDto->setPublicLinkId($publicLinkData['id']);
                $accountActionsDto->setPublicLinkCreatorId($publicLinkData['userId']);

                $baseUrl = rtrim($this->configData->getApplicationUrl() ?: $this->uriContext->getWebUri(), '/');

                $this->view->assign(
                    'publicLinkUrl',
                    $this->publicLinkService->buildLinkUrl(
                        $baseUrl,
                        $publicLinkData['hash']
                    )
                );
                $this->view->assign('publicLinkId', $publicLinkData['id']);
            } catch (NoSuchItemException $e) {
                $this->view->assign('publicLinkId', 0);
                $this->view->assign('publicLinkUrl', null);
            }

            $this->view->assign('publicLinkShow', true);
        } else {
            $this->view->assign('publicLinkShow', false);
        }

        $userData = $this->context->getUserData();
        $userProfileData = $this->context->getUserProfile() ?? new ProfileData();

        $this->view->assign(
            'allowPrivate',
            ($userProfileData->isAccPrivate()
             && $accountData->getUserId() === $userData->id)
            || $userData->isAdminApp
        );

        $this->view->assign(
            'allowPrivateGroup',
            ($userProfileData->isAccPrivateGroup()
             && $accountData->getUserGroupId() === $userData->userGroupId)
            || $userData->isAdminApp
        );

        $this->assignPasswordDate($accountData->getPassDate());
        $this->view->assign(
            'accountPassDateChange',
            $accountData->getPassDateChange() > 0
                ? gmdate('Y-m-d', $accountData->getPassDateChange())
                : 0
        );
        $this->view->assign('linkedAccounts', $this->accountService->getLinked($this->accountId));
        $parentId = (int)$accountData->getParentId();
        $this->view->assign('passwordSourceName', $parentId > 0 && $this->accountService->isVisible($parentId)
            ? $this->accountService->getById($parentId)->getName()
            : null);

        $this->view->assign('accountId', $accountData->getId());
        $this->view->assign('accountData', $accountData);
        $this->view->assign('gotData', true);

        $this->view->assign(
            'accountActions',
            $this->accountActionsHelper->getActionsForAccount(
                $this->accountPermission,
                $accountActionsDto
            )
        );
        $this->view->assign(
            'accountActionsMenu',
            $this->accountActionsHelper->getActionsGrouppedForAccount(
                $this->accountPermission,
                $accountActionsDto
            )
        );

        $this->setViewCommon($accountData);
    }

    /**
     * Sets account's view variables for copying an account without leaking source
     * history, linked accounts, public links, or source privacy flags.
     *
     * @throws AccountPermissionException
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws NoSuchPropertyException
     * @throws QueryException
     * @throws SPException
     * @throws ServiceException
     * @throws UnauthorizedActionException
     */
    public function setViewForCopy(AccountEnrichedDto $accountEnrichedDto): void
    {
        if (!$this->actionGranted) {
            throw new UnauthorizedActionException();
        }

        $sourceAccountId = $accountEnrichedDto->getAccountView()->getId();
        $this->accountPermission = $this->checkAccess($accountEnrichedDto);

        $accountData = $accountEnrichedDto->getAccountView();

        $selectUsers = SelectItemAdapter::factory($this->userService->getAll());
        $selectUserGroups = SelectItemAdapter::factory($this->userGroupService->getAll());
        $selectTags = SelectItemAdapter::factory($this->tagService->getAll());

        $usersView = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUsers(),
                static fn($value) => (int)$value->isEdit === 0
            )
        );

        $usersEdit = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUsers(),
                static fn($value) => (int)$value->isEdit === 1
            )
        );

        $userGroupsView = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUserGroups(),
                static fn($value) => (int)$value->isEdit === 0
            )
        );

        $userGroupsEdit = SelectItemAdapter::getIdFromArrayOfObjects(
            array_filter(
                $accountEnrichedDto->getUserGroups(),
                static fn($value) => (int)$value->isEdit === 1
            )
        );

        $userData = $this->context->getUserData();
        $userProfileData = $this->context->getUserProfile() ?? new ProfileData();

        $accountPrivate = new AccountPrivate();

        if ($itemPresetPrivate =
            $this->itemPresetService->getForCurrentUser(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
        ) {
            $accountPrivate = $itemPresetPrivate->hydrate(AccountPrivate::class) ?? $accountPrivate;
        }

        $this->view->assign('otherUsersView', $selectUsers->getItemsFromModelSelected($usersView));
        $this->view->assign('otherUsersEdit', $selectUsers->getItemsFromModelSelected($usersEdit));
        $this->view->assign('otherUserGroupsView', $selectUserGroups->getItemsFromModelSelected($userGroupsView));
        $this->view->assign('otherUserGroupsEdit', $selectUserGroups->getItemsFromModelSelected($userGroupsEdit));
        $this->view->assign('users', $selectUsers->getItemsFromModelSelected([$userData->id]));
        $this->view->assign('userGroups', $selectUserGroups->getItemsFromModelSelected([$userData->userGroupId]));
        $this->view->assign(
            'tags',
            $selectTags->getItemsFromModelSelected(
                SelectItemAdapter::getIdFromArrayOfObjects($accountEnrichedDto->getTags())
            )
        );
        $this->view->assign('historyData', []);
        $this->view->assign('isModified', false);
        $this->view->assign('maxFileSize', round($this->configData->getFilesAllowedSize() / 1024, 1));
        $this->view->assign('filesAllowedExts', implode(',', $this->configData->getFilesAllowedExts()));
        $this->view->assign('publicLinkShow', false);
        $this->view->assign('publicLinkId', 0);
        $this->view->assign('publicLinkUrl', null);
        $this->view->assign('allowPrivate', $userProfileData->isAccPrivate() || $userData->isAdminApp);
        $this->view->assign('allowPrivateGroup', $userProfileData->isAccPrivateGroup() || $userData->isAdminApp);
        $this->view->assign('privateUserCheck', $accountPrivate->isPrivateUser());
        $this->view->assign('privateUserGroupCheck', $accountPrivate->isPrivateGroup());
        $this->view->assign('accountPassDate', '');
        $this->view->assign('accountPassDateChange', date('Y-m-d', time() + 7776000));
        $this->view->assign('linkedAccounts', []);
        $this->view->assign('accountId', 0);
        $this->view->assign('accountData', $accountData);
        $this->view->assign('gotData', true);
        $this->view->assign('copyAction', true);

        $this->accountId = $sourceAccountId;

        $this->view->assign(
            'accountActions',
            $this->accountActionsHelper->getActionsForAccount(
                $this->accountPermission,
                new AccountActionsDto(0)
            )
        );
        $this->view->assign(
            'accountActionsMenu',
            $this->accountActionsHelper->getActionsGrouppedForAccount(
                $this->accountPermission,
                new AccountActionsDto(0)
            )
        );

        $this->setViewCommon($accountData);
        $this->view->assign('accountId', 0);
        $this->accountId = null;
    }

    /**
     * Comprobar si el usuario dispone de acceso al módulo
     *
     * @param AccountEnrichedDto $accountEnrichedDto
     *
     * @return AccountPermission
     * @throws AccountPermissionException
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function checkAccess(AccountEnrichedDto $accountEnrichedDto): AccountPermission
    {
        $accountPermission = $this->accountAclService->getAcl(
            $this->actionId,
            AccountAclDto::makeFromAccount($accountEnrichedDto)
        );

        if ($accountPermission->checkAccountAccess($this->actionId) === false) {
            throw new AccountPermissionException();
        }

        return $accountPermission;
    }

    /**
     * Sets account's view common data
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     * @throws ServiceException
     */
    protected function setViewCommon(?\SP\Domain\Account\Models\AccountView $accountData = null): void
    {
        $this->view->assign('isView', $this->isView);

        $this->view->assign('accountIsHistory', false);

        $this->view->assign(
            'customFields',
            $this->getCustomFieldsForItem(
                AclActionsInterface::ACCOUNT,
                $this->accountId,
                $this->customFieldService
            )
        );

        $this->view->assign(
            'categories',
            SelectItemAdapter::factory($this->categoryService->getAll())->getItemsFromModel()
        );
        $clients = SelectItemAdapter::factory(
                $this->acl->checkUserAccess(AclActionsInterface::CLIENT)
                    ? $this->clientService->getAll()
                    : $this->clientService->getAllForUser()
            )->getItemsFromModel();
        if ($accountData !== null && $accountData->getClientId() !== null
            && !in_array($accountData->getClientId(), array_map(static fn($client) => $client->getId(), $clients), true)
        ) {
            $clients[] = new \SP\Modules\Web\Mvc\View\Components\SelectItem(
                $accountData->getClientId(),
                $accountData->getClientName() ?? ''
            );
        }
        $this->view->assign('clients', $clients);
        $this->view->assign('mailRequestEnabled', $this->configData->isMailRequestsEnabled());
        $this->view->assign('passToImageEnabled', $this->configData->isAccountPassToImage());
        $this->view->assign('otherAccounts', $this->accountService->getForUser($this->accountId));
        $this->view->assign(
            'addClientEnabled',
            !$this->isView && $this->acl->checkUserAccess(AclActionsInterface::CLIENT)
        );
        $this->view->assign('addClientRoute', $this->acl->getRouteFor(AclActionsInterface::CLIENT_CREATE));
        $this->view->assign(
            'addCategoryEnabled',
            !$this->isView && $this->acl->checkUserAccess(AclActionsInterface::CATEGORY)
        );
        $this->view->assign('addCategoryRoute', $this->acl->getRouteFor(AclActionsInterface::CATEGORY_CREATE));
        $this->view->assign(
            'addTagEnabled',
            !$this->isView
            && $this->acl->checkUserAccess(AclActionsInterface::TAG)
        );
        $this->view->assign('addTagRoute', $this->acl->getRouteFor(AclActionsInterface::TAG_CREATE));
        $isEditAction = $this->actionId === AclActionsInterface::ACCOUNT_EDIT;

        $this->view->assign('editAction', $isEditAction);
        $this->view->assign(
            'fileUploadEnabled',
            $isEditAction
            && $this->accountPermission->isResultEdit()
            && $this->acl->checkUserAccess(AclActionsInterface::ACCOUNT_FILE_UPLOAD)
        );
        $this->view->assign('fileListRoute', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_FILE_LIST));
        $this->view->assign('fileUploadRoute', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_FILE_UPLOAD));
        $this->view->assign('disabled', $this->isView ? 'disabled' : '');
        $this->view->assign('readonly', $this->isView ? 'readonly' : '');
        $this->view->assign('showViewCustomPass', $this->accountPermission->isShowViewPass());
        $this->view->assign('accountAcl', $this->accountPermission);

        if ($this->accountId) {
            $baseUrl = ($this->configData->getApplicationUrl() ?? $this->uriContext->getWebUri()) .
                       $this->uriContext->getSubUri();

            $this->view->assign(
                'deepLink',
                Link::getDeepLink($this->accountId, $this->acl->getRouteFor($this->actionId), $this->configData, $baseUrl)
            );
        }
    }

    /**
     * Sets account's view for a blank form
     *
     * @throws UnauthorizedPageException
     * @throws ConstraintException
     * @throws NoSuchPropertyException
     * @throws QueryException
     * @throws SPException
     * @throws NoSuchItemException
     * @throws ServiceException
     * @throws UpdatedMasterPassException
     */
    public function setViewForBlank(): void
    {
        if (!$this->actionGranted) {
            throw new UnauthorizedActionException();
        }

        $this->accountPermission = new AccountPermission($this->actionId);

        $userProfileData = $this->context->getUserProfile() ?? new ProfileData();
        $userData = $this->context->getUserData();

        $this->accountPermission->setShowPermission(
            $userData->isAdminApp
            || $userData->isAdminAcc
            || $userProfileData->isAccPermission()
        );

        $accountPrivate = new AccountPrivate();

        if ($itemPresetPrivate =
            $this->itemPresetService->getForCurrentUser(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
        ) {
            $accountPrivate = $itemPresetPrivate->hydrate(AccountPrivate::class) ?? $accountPrivate;
        }

        $selectUsers = SelectItemAdapter::factory($this->userService->getAll());
        $selectUserGroups = SelectItemAdapter::factory($this->userGroupService->getAll());

        $itemPresetPermission = $this->itemPresetService->getForCurrentUser(
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION
        );

        $accountPermission = $itemPresetPermission?->hydrate(AccountPermissionPreset::class);

        $this->view->assign(
            'otherUsersView',
            $selectUsers->getItemsFromModelSelected($accountPermission?->getUsersView() ?? [])
        );
        $this->view->assign(
            'otherUsersEdit',
            $selectUsers->getItemsFromModelSelected($accountPermission?->getUsersEdit() ?? [])
        );
        $this->view->assign(
            'otherUserGroupsView',
            $selectUserGroups->getItemsFromModelSelected($accountPermission?->getUserGroupsView() ?? [])
        );
        $this->view->assign(
            'otherUserGroupsEdit',
            $selectUserGroups->getItemsFromModelSelected($accountPermission?->getUserGroupsEdit() ?? [])
        );

        $selectTags = SelectItemAdapter::factory($this->tagService->getAll());

        $this->view->assign('accountPassDateChange', date('Y-m-d', time() + 7776000));
        $this->view->assign('users', $selectUsers->getItemsFromModel());
        $this->view->assign('userGroups', $selectUserGroups->getItemsFromModel());
        $this->view->assign('tags', $selectTags->getItemsFromModel());
        $this->view->assign('allowPrivate', $userProfileData->isAccPrivate() || $userData->isAdminApp);
        $this->view->assign('allowPrivateGroup', $userProfileData->isAccPrivateGroup() || $userData->isAdminApp);
        $this->view->assign('privateUserCheck', $accountPrivate->isPrivateUser());
        $this->view->assign('privateUserGroupCheck', $accountPrivate->isPrivateGroup());
        $this->view->assign('accountId', 0);
        $this->view->assign('gotData', false);
        $this->view->assign(
            'accountActions',
            $this->accountActionsHelper->getActionsForAccount(
                $this->accountPermission,
                new AccountActionsDto($this->accountId)
            )
        );

        $this->setViewCommon();
    }
}
