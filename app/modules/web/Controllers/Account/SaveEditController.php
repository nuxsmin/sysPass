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
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SPException;

use function SP\__u;

/**
 * Class SaveEditController
 */
final class SaveEditController extends AccountSaveBase
{
    /**
     * Saves edit action
     *
     * @param int $id Account's ID
     *
     * @return ActionResponse
     * @throws SPException
     */
    #[Action(ResponseType::JSON)]
    public function saveEditAction(int $id): ActionResponse
    {
        if (!$this->acl->checkUserAccess(AclActionsInterface::ACCOUNT_EDIT)) {
            return ActionResponse::error(__u('You don\'t have permission to do this operation'));
        }

        if (!$this->accountService->canEdit($id)) {
            return ActionResponse::error(__u('You don\'t have permission to access this account'));
        }

        $this->accountForm->validateFor(AclActionsInterface::ACCOUNT_EDIT, $id);

        $account = $this->accountForm->getItemData();
        $params = $this->request->getRequest()->paramsPost();
        $originalName = $params->get('original_name');
        if (is_string($originalName) && $params->get('name') === $originalName) {
            // Omit unchanged names so the writer retains the current stored spelling.
            $account = $account->mutate(['name' => null]);
        }

        $this->accountService->update($id, $account);

        $this->eventDispatcher->notify(
            'edit.account',
            new Event(
                $this,
                function () use ($id) {
                    $accountDetails = $this->accountService->getByIdEnriched($id);

                    return EventMessage::build(__u('Account updated'))
                                       ->addDetail(__u('Account'), $accountDetails->getName())
                                       ->addDetail(__u('Client'), $accountDetails->getClientName());
                }
            )
        );

        return ActionResponse::ok(
            __u('Account updated'),
            [
                'itemId' => $id,
                'nextAction' => $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_VIEW),
            ]
        );
    }
}
