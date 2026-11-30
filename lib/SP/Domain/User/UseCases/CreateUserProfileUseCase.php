<?php

declare(strict_types=1);
/**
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


namespace SP\Domain\User\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\EventEmitter;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\User\Ports\IdentityCustomFieldService;
use SP\Domain\User\Ports\IdentityWriteTransaction;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserManagementAuthorizationService;
use SP\Domain\User\Exceptions\UserAuthorizationException;
use SP\Domain\User\UseCases\Dtos\CreateUserProfileCommand;
use SP\Domain\User\UseCases\Dtos\CreateUserProfileResult;

/**
 * Create UserProfile use case.
 *
 * @implements UseCase<CreateUserProfileCommand, CreateUserProfileResult>
 */
final readonly class CreateUserProfileUseCase implements UseCase
{
    /**
     * @param UserProfileService $userProfileService
     */
    public function __construct(
        private UserProfileService $userProfileService,
        private EventEmitter $eventEmitter,
        private UserManagementAuthorizationService $authorization,
        private IdentityWriteTransaction $transaction,
        private IdentityCustomFieldService $customFields
    ) {
    }

    public function execute(Command $command): CreateUserProfileResult
    {
        if (!$command instanceof CreateUserProfileCommand) {
            throw new LogicException(sprintf('Expected command %s', CreateUserProfileCommand::class));
        }

        $id = $this->transaction->run(function () use ($command): int {
            if (!$this->authorization->canGrantProfile($command->model)) {
                throw UserAuthorizationException::denied();
            }
            $id = $this->userProfileService->create($command->model);
            $this->customFields->save(AclActionsInterface::PROFILE, $id, $command->customFields, true);
            return $id;
        });

        $this->eventEmitter->emit(
            'create.userProfile',
            $this,
            EventMessage::build('Profile added')->addDetail('Name', $command->model->getName())
        );

        return new CreateUserProfileResult($id);
    }
}
