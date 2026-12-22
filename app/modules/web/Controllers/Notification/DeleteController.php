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
use SP\Domain\Http\Method;
use SP\Domain\Notification\Exceptions\NotificationException;
use SP\Domain\Notification\UseCases\DeleteNotificationUseCase;
use SP\Domain\Notification\UseCases\DeleteNotificationsUseCase;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationCommand;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationsCommand;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;

/**
 * Class DeleteController
 */
final class DeleteController extends NotificationSaveBase
{
    public function __construct(
        WebControllerHelper $webControllerHelper,
        private readonly DeleteNotificationUseCase $deleteNotificationUseCase,
        private readonly DeleteNotificationsUseCase $deleteNotificationsUseCase
    ) {
        parent::__construct($webControllerHelper);
    }

    #[Action(ResponseType::JSON)]
    public function deleteAction(?int $id = null): ActionResponse
    {
        if ($this->request->getMethod() !== Method::POST || !$this->userDto->isAdminApp
            || !$this->acl->checkUserAccess(AclActionsInterface::NOTIFICATION_DELETE)) {
            return ActionResponse::error(__u('You don\'t have permission to do this operation'));
        }

        try {
            if ($id === null) {
                [$ids, $total] = $this->selection();
                $result = $this->deleteNotificationsUseCase->execute(new DeleteNotificationsCommand($ids));

                return $this->selectionResponse($result->ids, $total, __u('Notifications deleted'));
            }

            $this->deleteNotificationUseCase->execute(new DeleteNotificationCommand($id));

            return $this->selectionResponse([$id], 1, __u('Notification deleted'));
        } catch (NotificationException $error) {
            return ActionResponse::error($error->getMessage());
        }
    }
}
