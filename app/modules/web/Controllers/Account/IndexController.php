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
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Modules\Web\Presenters\Helpers\Account\AccountSearchHelper;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

/**
 * Class IndexController
 */
final class IndexController extends AccountControllerBase
{

    public function __construct(
        WebControllerHelper                  $webControllerHelper,
        private readonly AccountSearchHelper $accountSearchHelper
    ) {
        parent::__construct($webControllerHelper);
    }

    /**
     * @return ActionResponse
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[Action(ResponseType::HTML)]
    public function indexAction(): ActionResponse
    {
        $this->view->addTemplate('search-page');
        $this->accountSearchHelper->getSearchBox();
        $this->accountSearchHelper->getAccountSearch();

        $this->eventDispatcher->notify('show.account.search', new Event($this));

        if (!$this->isAjax) {
            $this->upgradeView('search');
        }

        return ActionResponse::ok($this->render());
    }
}
