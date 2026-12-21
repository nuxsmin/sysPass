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

namespace SP\Modules\Web\Controllers\Account;

use SP\Domain\Core\Events\Event;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;

/** Both transports must apply the same account ACL and audit the same view. */
abstract class AccountDetailsBase extends AccountViewBase
{
    final protected function prepareDetails(int $id): void
    {
        $this->accountHelper->initializeFor(AclActionsInterface::ACCOUNT_VIEW);

        $accountEnrichedDto = $this->accountService->withTags(
            $this->accountService->withUserGroups(
                $this->accountService->withUsers(
                    new AccountEnrichedDto($this->accountService->getByIdEnriched($id))
                )
            )
        );

        $this->accountHelper->setIsView(true);
        $this->accountHelper->setViewForAccount($accountEnrichedDto);
        $this->view->addTemplate('account');

        $this->view->assign(
            'title',
            [
                'class' => 'titleNormal',
                'name' => __('Account Details'),
                'icon' => $this->icons->getIconByName('view')->getIcon(),
            ]
        );

        $this->accountService->incrementViewCounter($id);

        $this->eventDispatcher->notify('show.account', new Event($this));
    }
}
