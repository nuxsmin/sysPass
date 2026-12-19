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

namespace SP\Modules\Web\Presenters\Helpers\Account;

use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\MasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\User\Services\UpdatedMasterPassException;
use SP\Modules\Web\Presenters\Helpers\HelperBase;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__u;

/**
 * Class AccountHelperBase
 */
abstract class AccountHelperBase extends HelperBase
{
    protected ?int $actionId      = null;
    protected bool $isView        = false;
    protected bool $actionGranted = false;

    public function __construct(
        ConfigFileService $config,
        Context $context,
        EventDispatcherInterface $eventDispatcher,
        TemplateInterface                       $template,
        RequestService                          $request,
        protected readonly AclInterface         $acl,
        protected readonly AccountActionsHelper $accountActionsHelper,
        private readonly MasterPassService      $masterPassService
    ) {
        parent::__construct($config, $context, $eventDispatcher, $template, $request);
    }

    /**
     * @param bool $isView
     */
    public function setIsView(bool $isView): void
    {
        $this->isView = $isView;
    }

    protected function assignPasswordDate(?int $timestamp): void
    {
        $this->view->assign('accountPassDate', $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '');
    }

    /**
     * @throws UnauthorizedPageException
     * @throws UpdatedMasterPassException
     */
    final public function initializeFor(int $actionId): void
    {
        if (!$this->acl->checkUserAccess($actionId)) {
            throw new UnauthorizedPageException(SPException::INFO);
        }

        if (!$this->masterPassService->checkUserUpdateMPass($this->context->getUserData()->lastUpdateMPass)
        ) {
            throw UpdatedMasterPassException::info(__u('The master password needs to be updated'));
        }

        $this->actionId = $actionId;
        $this->actionGranted = true;
    }
}
