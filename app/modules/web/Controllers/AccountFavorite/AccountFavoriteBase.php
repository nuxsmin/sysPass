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

namespace SP\Modules\Web\Controllers\AccountFavorite;

use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\AccountToFavoriteService;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Modules\Web\Controllers\SimpleControllerBase;
use SP\Modules\Web\Mvc\Controller\SimpleControllerHelper;

/**
 * Class AccountFavoriteBase
 */
abstract class AccountFavoriteBase extends SimpleControllerBase
{

    /**
     * @throws SessionTimeout
     * @throws SPException
     */
    public function __construct(
        SimpleControllerHelper                      $simpleControllerHelper,
        protected readonly AccountToFavoriteService $accountToFavoriteService,
        private readonly AccountService             $accountService,
        private readonly AccountAclService          $accountAclService
    ) {
        parent::__construct($simpleControllerHelper);

        $this->checks();
    }

    protected function checkFavoriteAccess(int $action, int $accountId): void
    {
        if (!$this->acl->checkUserAccess($action)) {
            throw new UnauthorizedPageException(SPException::INFO);
        }

        if (!$this->accountService->isVisible($accountId, false)) {
            throw new AccountPermissionException(SPException::INFO);
        }

        try {
            $account = new AccountEnrichedDto($this->accountService->getByIdEnriched($accountId));
            $account = $this->accountService->withUsers($account);
            $account = $this->accountService->withUserGroups($account);
        } catch (NoSuchItemException) {
            throw new AccountPermissionException(SPException::INFO);
        }

        $viewAction = AclActionsInterface::ACCOUNT_VIEW;
        $permission = $this->accountAclService->getAcl($viewAction, AccountAclDto::makeFromAccount($account));
        if (!$permission->checkAccountAccess($viewAction)) {
            throw new AccountPermissionException(SPException::INFO);
        }
    }
}
