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

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;
use function SP\logger;

/**
 * Class LogoutController
 *
 * @package SP\Modules\Web\Controllers
 */
final class LogoutController extends ControllerBase
{
    public function __construct(
        WebControllerHelper $helper,
        private readonly ?LocalTotpChallenge $localChallenge = null,
    ) {
        parent::__construct($helper);
    }

    /**
     * Logout action
     */
    #[Action(ResponseType::PLAIN_TEXT)]
    public function logoutAction(): ActionResponse
    {
        if ($this->session->isLoggedIn() !== true) {
            if ($this->session instanceof Session && $this->session->getPendingLogin() !== null) {
                try {
                    $this->localChallenge?->cancel($this->session);
                } catch (\Throwable) {
                    logger('Unable to cancel pending sign-in', 'WARNING');
                }
                $this->session->invalidate();
            }

            $this->router->response()->header('Cache-Control', 'no-store')->redirect('index.php?r=login&loggedOut=1');

            return ActionResponse::ok('');
        }

        $inactiveTime = abs(round((time() - $this->session->getLastActivity()) / 60, 2));
        $totalTime = abs(round((time() - $this->session->getStartActivity()) / 60, 2));

        $this->eventDispatcher->notify(
            'logout',
            new Event(
                $this,
                EventMessage::build()
                            ->addDescription(__u('Logout session'))
                            ->addDetail(__u('User'), $this->session->getUserData()->login)
                            ->addDetail(__u('Inactive time'), $inactiveTime.' min.')
                            ->addDetail(__u('Total time'), $totalTime.' min.')
            )
        );

        SessionLifecycleHandler::clean();

        $notice = $this->request->analyzeBool('forced', false) ? SessionEndNotice::Ended : SessionEndNotice::SignedOut;
        $notice->storeAfterInvalidation();

        $this->router->response()->header('Cache-Control', 'no-store')->redirect('index.php?r=login&loggedOut=1');

        return ActionResponse::ok('');
    }
}
