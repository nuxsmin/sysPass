<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;
use SP\Modules\Web\Presenters\TotpRecoveryPage;

final class RecoveryController extends ControllerBase
{
    public function __construct(
        private readonly WebControllerHelper $helper,
        private readonly WebTotpRecovery $recovery,
        private readonly TotpRecoveryPage $page,
    ) {
        parent::__construct($helper);
    }

    #[Action(ResponseType::JSON)]
    public function recoveryAction(): ActionResponse
    {
        if ($this->helper->recoverySessionExpired()) {
            $this->checkLoggedIn();
        }
        if (!$this->session instanceof Session || !$this->session->getAuthCompleted()) {
            throw new UnauthorizedPageException(SPException::INFO);
        }

        $result = $this->recovery->manage($this->session);
        $csrf = is_array($result->extra) && ($result->extra['enrollFlow'] ?? false) === true
            ? $this->session->getTotpEnrollCsrf()
            : $this->session->getTotpRecoveryCsrf();

        return $this->page->respond(
            $this->router->response(), 'login/recovery', $csrf,
            $result,
            $this->session->getUserData()->id,
        );
    }
}
