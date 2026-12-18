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
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Util\ErrorUtil;

/**
 * Class ResetController
 */
final class ResetController extends ControllerBase
{
    #[Action(ResponseType::PLAIN_TEXT)]
    public function resetAction(?string $hash = null): ActionResponse
    {
        $showForm = $hash !== null && $this->configData->isMailEnabled();
        $this->layoutHelper->getCustomLayout('reset', $showForm ? 'password-reset-completion' : 'reset');

        if ($showForm) {
            $this->view->assign('hash', $hash);
        } else {
            ErrorUtil::showErrorInView($this->view, self::ERR_UNAVAILABLE, false, 'reset');
        }

        return ActionResponse::ok($this->render());
    }
}
