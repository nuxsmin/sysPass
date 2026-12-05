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

namespace SP\Modules\Web\Controllers\User;


use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Exceptions\UserUpdateException;

use function SP\__;

/**
 * Class EditController
 */
final class EditController extends UserViewBase
{
    #[Action(ResponseType::JSON)]
    public function editAction(int $id): ActionResponse
    {
        try {
            $actorId = $this->session->getUserData()->id;
            if ($actorId === null) {
                throw UserUpdateException::editDenied();
            }
            $actor = $this->getUser($actorId);
            $canEditSecurity = $actor->canUpdateUsers(detailsOnly: false);
            if (!$canEditSecurity && ($actor->isDisabled()
                || !$actor->canUpdateUsers(detailsOnly: true, profile: $this->getUserProfile($actor->getUserProfileId())))
            ) {
                throw UserUpdateException::editDenied();
            }

            $this->view->assign('header', __('Edit User'));
            $this->view->assign('isView', false);
            $this->view->assign('detailsOnly', !$canEditSecurity);
            $this->view->assign('canEditUserRoles', $canEditSecurity);
            $this->view->assign('route', 'user/saveEdit/'.$id);

            $this->setViewData($id);
        } catch (SPException $e) {
            return ActionResponse::error($e->getMessage(), $e->getHint());
        }

        $this->eventDispatcher->notify('show.user.edit', new Event($this));

        return ActionResponse::ok('', ['html' => $this->render()]);
    }
}
