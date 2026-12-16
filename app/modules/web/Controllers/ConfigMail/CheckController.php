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

namespace SP\Modules\Web\Controllers\ConfigMail;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Dtos\ConfigInput;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Notification\Dtos\MailParams;
use SP\Domain\Notification\Ports\MailService;
use SP\Modules\Web\Controllers\SimpleControllerBase;
use SP\Modules\Web\Mvc\Controller\SimpleControllerHelper;

use function SP\__u;

/**
 * Class CheckController
 */
final class CheckController extends SimpleControllerBase
{
    public function __construct(
        SimpleControllerHelper       $simpleControllerHelper,
        private readonly MailService $mailService
    ) {
        parent::__construct($simpleControllerHelper);
    }

    /**
     * @throws ValidationException
     * @throws ServiceException
     */
    #[Action(ResponseType::JSON)]
    public function checkAction(): ActionResponse
    {
        $mailParams = $this->handleMailConfig();

        $mailRecipients = ConfigInput::mailAddresses($this->request->analyzeString('mail_recipients', ''));

        if ($mailParams->getServer() === '' || $mailParams->getFrom() === '' || $mailRecipients === []) {
            return ActionResponse::error(__u('Missing Mail parameters'));
        }

        $recipient = $mailRecipients[array_key_first($mailRecipients)];
        $this->mailService->check($mailParams, $recipient);

        $this->eventDispatcher->notify(
            'send.mail.check',
            new Event(
                $this,
                EventMessage::build(__u('Email sent'))->addDetail(__u('Recipient'), $recipient)
            )
        );

        return ActionResponse::ok(__u('Email sent'), [__u('Please, check your inbox')]);
    }

    /**
     * @throws ValidationException
     */
    private function handleMailConfig(): MailParams
    {
        $server = $this->request->analyzeString('mail_server');
        $port = $this->request->analyzeInt('mail_port', 25);
        $user = $this->request->analyzeString('mail_user');
        $password = $this->request->analyzeEncrypted('mail_pass');
        $security = $this->request->analyzeString('mail_security');
        $authEnabled = $this->request->analyzeBool('mail_auth_enabled', false);

        if ($authEnabled && $password === '***') {
            $password = $this->configData->getMailPass();
            if ($password === null || $password === ''
                || $server !== $this->configData->getMailServer()
                || $port !== $this->configData->getMailPort()
                || $user !== ($this->configData->getMailUser() ?? '')
                || strcasecmp($security ?? '', $this->configData->getMailSecurity() ?? '') !== 0
            ) {
                throw new ValidationException(__u('Enter the SMTP password to test these settings'));
            }
        }

        return new MailParams(
            $server,
            $port,
            $user,
            $password,
            $security,
            $this->request->analyzeEmail('mail_from'),
            $authEnabled
        );
    }

    /**
     * @throws SPException
     * @throws SessionTimeout
     * @throws UnauthorizedPageException
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_MAIL);
    }
}
