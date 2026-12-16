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

namespace SP\Domain\Notification\Services;

use Exception;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Common\Providers\Html;
use SP\Domain\Notification\Dtos\MailParams;
use SP\Domain\Notification\MailerException;
use SP\Domain\Notification\Ports\MailerInterface;
use SP\Domain\Notification\Ports\MailMessageFormatterInterface;
use SP\Domain\Notification\Ports\MailService;
use Throwable;

use function SP\__u;

/**
 * Class Mail
 */
final class Mail extends Service implements MailService
{
    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly MailerInterface               $mailer,
        private readonly UriContextInterface           $uriContext,
        private readonly MailMessageFormatterInterface $mailMessageFormatter
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    public static function getParamsFromConfig(ConfigDataInterface $configData): MailParams
    {
        return new MailParams(
            $configData->getMailServer() ?? '',
            $configData->getMailPort(),
            $configData->getMailUser() ?? '',
            $configData->getMailPass() ?? '',
            $configData->getMailSecurity() ?? '',
            $configData->getMailFrom() ?? '',
            $configData->isMailAuthenabled()
        );
    }

    /**
     * Checks mail params by sending a test email
     *
     * @throws ServiceException
     */
    public function check(MailParams $mailParams, string $to): void
    {
        try {
            $mailMessage = (new MailMessage())
                ->setTitle(__u('Mail test'))
                ->addDescription(
                    __u('This is a test email in order to verify that the configuration is working right.')
                )
                ->setFooter($this->getEmailFooter());

            $sent = $this->mailer
                ->configure($mailParams)
                ->isHTML()
                ->addAddress($to)
                ->subject($this->getSubjectForAction($mailMessage->getTitle()))
                ->body($this->mailMessageFormatter->composeHtml($mailMessage))
                ->send();

            if (!$sent) {
                throw MailerException::submissionFailed();
            }
        } catch (Exception $e) {
            $this->eventDispatcher->notify('exception', new Event($e));

            throw ServiceException::error(__u('Error while sending the email'), $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Devolver el pie del email con la firma de la aplicación
     */
    private function getEmailFooter(): array
    {
        $baseUrl = $this->config->getConfigData()->getApplicationUrl() ?: $this->uriContext->getWebUri();

        return [
            '',
            '--',
            sprintf('%s - %s', AppInfoInterface::APP_NAME, AppInfoInterface::APP_DESC),
            Html::anchorText(Html::getSafeUrl($baseUrl)),
        ];
    }

    /**
     * @param string $subject
     * @param array|string $to
     * @param MailMessage $mailMessage
     *
     * @throws MailerException
     * @throws ServiceException
     */
    public function send(string $subject, string|array $to, MailMessage $mailMessage): void
    {
        $mailer = $this->mailer->newMessage($mailMessage->sensitive);

        if (!is_array($to)) {
            $to = [$to];
        }

        foreach ($to as $addr) {
            $mailer->addAddress($addr);
        }

        $mailMessage->setFooter($this->getEmailFooter());

        $mailer
            ->isHTML()
            ->subject($this->getSubjectForAction($subject))
            ->body($this->mailMessageFormatter->composeHtml($mailMessage));

        $this->sendMail($mailer, $mailMessage->sensitive);
    }

    /**
     * @param $action
     *
     * @return string
     */
    private function getSubjectForAction($action): string
    {
        return sprintf('%s - %s', AppInfoInterface::APP_NAME, $action);
    }

    /**
     * @throws ServiceException
     */
    private function sendMail(MailerInterface $mailer, bool $sensitive): void
    {
        try {
            if (!$mailer->send()) {
                throw MailerException::submissionFailed();
            }
        } catch (Exception $e) {
            if ($sensitive) {
                // The caller records a sanitized diagnostic, so avoid forwarding transport text.
                throw $e instanceof MailerException && $e->getCode() === MailerException::SUBMISSION_FAILED
                    ? $e
                    : MailerException::submissionFailed((int)$e->getCode());
            }

            $this->eventDispatcher->notify('exception', new Event($e));

            throw ServiceException::error(__u('Error while sending the email'));
        }

        $event = EventMessage::build()->addDescription(__u('Email sent'));

        if (!$sensitive) {
            $event->addDetail(
                __u('Recipient'),
                implode(',', array_column($mailer->getToAddresses(), 0))
            );
        }

        try {
            $this->eventDispatcher->notify('send.mail', new Event($this, $event));
        } catch (Throwable $e) {
            throw MailerException::auditFailed($e);
        }
    }
}
