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

namespace SP\Domain\Notification\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\EventEmitter;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Database\Exceptions\TransactionCommittedException;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationsCommand;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationsResult;

/**
 * Delete a selection of notifications use case.
 *
 * @implements UseCase<DeleteNotificationsCommand, DeleteNotificationsResult>
 */
final readonly class DeleteNotificationsUseCase implements UseCase
{
    /**
     * @param NotificationService<\SP\Domain\Notification\Models\Notification> $notificationService
     */
    public function __construct(
        private NotificationService $notificationService,
        private EventEmitter $eventEmitter
    ) {
    }

    public function execute(Command $command): DeleteNotificationsResult
    {
        if (!$command instanceof DeleteNotificationsCommand) {
            throw new LogicException(sprintf('Expected command %s', DeleteNotificationsCommand::class));
        }

        if ($command->ids === []) {
            return new DeleteNotificationsResult([]);
        }

        try {
            if ($command->admin) {
                $this->notificationService->deleteAdminBatch($command->ids);
            } else {
                $this->notificationService->deleteByIdBatch($command->ids);
            }
        } catch (TransactionCommittedException) {
            // The rows were committed before the transaction-end observer failed.
        }

        $this->eventEmitter->emit(
            'delete.notification.selection',
            $this,
            EventMessage::build()->addDescription('Notifications deleted')
        );

        return new DeleteNotificationsResult($command->ids);
    }
}
