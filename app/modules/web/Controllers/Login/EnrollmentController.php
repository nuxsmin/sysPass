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

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;
use SP\Modules\Web\Presenters\TotpRecoveryPage;

final class EnrollmentController extends ControllerBase
{
    public function __construct(
        WebControllerHelper $helper,
        private readonly WebTotpRecovery $recovery,
        private readonly TotpRecoveryPage $page,
    ) {
        parent::__construct($helper);
    }

    #[Action(ResponseType::JSON)]
    public function enrollmentAction(): ActionResponse
    {
        if (!$this->session instanceof Session
            || ($pending = $this->session->getPendingLogin())?->step !== PendingLoginStep::Enrollment
        ) {
            throw new UnauthorizedPageException(SPException::INFO);
        }

        $csrf = $this->session->getCSRF();

        return $this->page->respond(
            $this->router->response(), 'login/enrollment', $csrf,
            $this->recovery->pending($this->session, $pending),
            $pending->userId,
        );
    }
}
