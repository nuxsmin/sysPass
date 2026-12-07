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

namespace SP\Modules\Web\Controllers\UserPassReset;

use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Notification\MailerException;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\UseCases\Dtos\RequestPasswordResetCommand;
use SP\Domain\User\UseCases\RequestPasswordResetUseCase;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;
use Throwable;

use function SP\__u;
use function SP\logger;

/**
 * Class SaveRequestController
 */
final class SaveRequestController extends UserPassResetSaveBase
{
    public function __construct(
        WebControllerHelper $webControllerHelper,
        TrackService $trackService,
        private readonly RequestPasswordResetUseCase $requestPasswordResetUseCase
    ) {
        parent::__construct($webControllerHelper, $trackService);
    }

    #[Action(ResponseType::JSON)]
    public function saveRequestAction(): ActionResponse
    {
        try {
            $blocked = $this->trackingLimitReached();
            // Count submissions before processing any identity data.
            $this->recordAttempt();
        } catch (Throwable $e) {
            $this->logFailure($e);

            return ActionResponse::error(__u('The request could not be completed. Please try again.'));
        }

        if ($blocked) {
            return ActionResponse::error(__u('Attempts exceeded'));
        }

        try {
            $login = $this->request->analyzeString('login');
            $email = $this->request->analyzeUnsafeString('email');
        } catch (\TypeError) {
            return ActionResponse::error(__u('Wrong data'));
        }

        if ($login === null || $login === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ActionResponse::error(__u('Wrong data'));
        }

        try {
            $this->requestPasswordResetUseCase->execute(
                new RequestPasswordResetCommand($login, $email)
            );
        } catch (Throwable $e) {
            $this->logFailure($e);
        }

        return ActionResponse::ok(
            __u('If the provided details match an eligible account, password reset instructions will be sent to the associated email address.')
        );
    }

    private function logFailure(Throwable $failure): void
    {
        // Transport and persistence exceptions can contain request data in messages or traces.
        $description = sprintf(
            'Password recovery request failed (%s, code %s, %s:%d)',
            $failure::class,
            $failure->getCode(),
            basename($failure->getFile()),
            $failure->getLine()
        );

        if ($failure instanceof MailerException && ($detail = $failure->getDiagnosticDetail()) !== null) {
            $description .= ': ' . $detail;
        }

        try {
            logger($description, 'EXCEPTION');
        } catch (Throwable) {
            // The file logger must not change the public response.
        }

        try {
            $this->eventDispatcher->notify('exception', new Event(SPException::error($description)));
        } catch (Throwable) {
            // A failing receiver must not change the public response.
        }
    }
}
