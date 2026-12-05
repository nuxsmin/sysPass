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


use Exception;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Http\Method;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\User\Ports\UserPassRecoverService;
use SP\Domain\User\UseCases\Dtos\UpdateUserCommand;
use SP\Domain\User\UseCases\UpdateUserUseCase;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;
use function SP\processException;

/**
 * Class SaveEditController
 */
final class SaveEditController extends UserSaveBase
{
    public function __construct(
        WebControllerHelper    $webControllerHelper,
        private readonly UpdateUserUseCase $updateUserUseCase,
        CustomFieldDataService $customFieldService,
        MailService            $mailService,
        UserPassRecoverService $userPassRecoverService
    ) {
        parent::__construct(
            $webControllerHelper,
            $customFieldService,
            $mailService,
            $userPassRecoverService
        );
    }

    #[Action(ResponseType::JSON)]
    public function saveEditAction(int $id): ActionResponse
    {
        if ($this->request->getMethod() !== Method::POST) {
            return ActionResponse::error(__u('You don\'t have permission to do this operation'));
        }

        try {
            $actorId = $this->session->getUserData()->id;
            if ($actorId === null) {
                return ActionResponse::error(__u('You don\'t have permission to do this operation'));
            }

            $fields = $this->router->request()->paramsPost()->keys();
            if (array_diff($fields, ['name', 'notes', 'isAjax', 'sk', 'csrf']) === []) {
                $this->updateUserUseCase->execute(new UpdateUserCommand(
                    $this->form->validateDetails($id),
                    $actorId,
                    detailsOnly: true,
                ));

                return ActionResponse::ok(__u('User updated'));
            }

            $this->form->validateFor(AclActionsInterface::USER_EDIT, $id);

            $user = $this->form->getItemData();
            $user = $user->mutate([
                'ssoLogin' => $this->configData->isAuthBasicAutoLoginEnabled() ? $user->getSsoLogin() : null,
                'isChangePass' => $this->configData->isMailEnabled() ? $user->isChangePass() : null,
            ]);
            $result = $this->updateUserUseCase->execute(new UpdateUserCommand(
                $user,
                $actorId,
                customFields: self::getCustomFieldsFromRequest($this->request) ?? [],
            ));

            if ($result->recoveryToken !== null) {
                $warning = ActionResponse::warning(
                    __u('User updated, but the password change email could not be sent'),
                    ['committed' => true],
                );
                $email = $user->getEmail();
                if ($email === null || $email === '') {
                    return $warning;
                }
                try {
                    $this->sendPasswordChangeNotice($email, $result->recoveryToken);
                } catch (Exception) {
                    return $warning;
                }
            }
        } catch (SPException $e) {
            return ActionResponse::error($e->getMessage(), $e->getHint());
        } catch (Exception $e) {
            processException($e);

            $this->eventDispatcher->notify('exception', new Event($e));

            return ActionResponse::error($e->getMessage());
        }

        return ActionResponse::ok(__u('User updated'));
    }
}
