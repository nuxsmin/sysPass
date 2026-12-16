<?php
declare(strict_types=1);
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

namespace SP\Tests\Domain\Notification\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;
use SP\Domain\Core\Context\ContextException;
use SP\Core\Messages\MailMessageFormatter;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Notification\Dtos\MailParams;
use SP\Domain\Notification\MailerException;
use SP\Domain\Notification\Ports\MailerInterface;
use SP\Domain\Notification\Services\Mail;
use SP\Domain\Notification\Services\PhpMailerService;
use SP\Tests\Generators\ConfigDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Class MailTest
 */
#[Group('unitary')]
class MailTest extends UnitaryTestCase
{

    private Mail                       $mail;
    private MailerInterface|MockObject $mailer;

    #[Test]
    public function consecutiveMessagesKeepTheirRecipientsIsolated(): void
    {
        $recipients = new \ArrayObject();
        $transport = new class ($recipients) extends PHPMailer {
            public function __construct(private readonly \ArrayObject $recipients)
            {
                parent::__construct();
            }

            public function send(): bool
            {
                $this->recipients[] = array_column($this->getToAddresses(), 0);

                return true;
            }
        };
        $mail = new Mail(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            new PhpMailerService($transport),
            $this->createStub(UriContextInterface::class),
            new MailMessageFormatter()
        );

        $mail->send('Tracking notification', 'operator@example.test', new MailMessage());
        $mail->send('Password Change', 'recipient@example.test', new MailMessage(sensitive: true));

        self::assertSame(
            [['operator@example.test'], ['recipient@example.test']],
            $recipients->getArrayCopy()
        );
    }

    #[Test]
    public function sensitiveMailDisablesSmtpDebugOnItsOwnMessage(): void
    {
        $debugLevels = new \ArrayObject();
        $transport = new class ($debugLevels) extends PHPMailer {
            public function __construct(private readonly \ArrayObject $debugLevels)
            {
                parent::__construct();
            }

            public function send(): bool
            {
                $this->debugLevels[] = [$this->SMTPDebug, $this->getSMTPInstance()->getDebugLevel()];

                return true;
            }
        };
        $transport->getSMTPInstance()->setDebugLevel(SMTP::DEBUG_SERVER);
        $mailer = (new PhpMailerService($transport, debug: true))
            ->configure(Mail::getParamsFromConfig($this->config->getConfigData()));
        $mail = new Mail(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $mailer,
            $this->createStub(UriContextInterface::class),
            new MailMessageFormatter()
        );

        $mail->send('Password Change', 'recipient@example.test', new MailMessage(sensitive: true));
        $mail->send('Ordinary notification', 'operator@example.test', new MailMessage());

        self::assertSame(
            [[SMTP::DEBUG_OFF, SMTP::DEBUG_OFF], [SMTP::DEBUG_SERVER, SMTP::DEBUG_SERVER]],
            $debugLevels->getArrayCopy()
        );
    }

    #[Test]
    public function reconfiguredMailerUsesDraftEnvelopeSenderAndReplyTo(): void
    {
        $sent = new \ArrayObject();
        $transport = new class ($sent) extends PHPMailer {
            public function __construct(private readonly \ArrayObject $sent)
            {
                parent::__construct();
            }

            public function send(): bool
            {
                $this->sent[] = [$this->Sender, array_column($this->getReplyToAddresses(), 0), $this->SMTPAuth];

                return true;
            }
        };
        $saved = (new PhpMailerService($transport))->configure(
            new MailParams('smtp.test', 25, 'mailer', 'test-only', '', 'saved@example.test', true)
        );
        $draft = $saved->configure(
            new MailParams('smtp.test', 25, '', '', '', 'draft@example.test', false)
        );

        $draft->send();
        $saved->send();

        self::assertSame([
            ['draft@example.test', ['draft@example.test'], false],
            ['saved@example.test', ['saved@example.test'], true],
        ], $sent->getArrayCopy());
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testSend()
    {
        $message = new MailMessage();
        $message->setTitle(self::$faker->colorName);
        $message->setDescription([self::$faker->text]);

        $to = self::$faker->email();

        $this->mailer
            ->expects($this->once())
            ->method('addAddress')
            ->with($to)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('isHtml')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('subject')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('body')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('send')
            ->willReturn(true);

        $this->mail->send('test', $to, $message);
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testSendWithAddresses()
    {
        $message = new MailMessage();
        $message->setTitle(self::$faker->colorName);
        $message->setDescription([self::$faker->text]);

        $to = array_map(static fn() => self::$faker->email(), range(0, 4));

        $this->mailer
            ->expects($this->exactly(5))
            ->method('addAddress')
            ->with(...self::withConsecutive([$to[0]], [$to[1]], [$to[2]], [$to[3]], [$to[4]]))
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('isHtml')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('subject')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('body')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('send')
            ->willReturn(true);

        $this->mail->send('test', $to, $message);
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheck()
    {
        $configData = $this->config->getConfigData();

        $mailParams = new MailParams(
            $configData->getMailServer(),
            $configData->getMailPort(),
            $configData->getMailUser(),
            $configData->getMailPass(),
            $configData->getMailSecurity(),
            $configData->getMailFrom(),
            $configData->isMailAuthenabled()
        );

        $to = self::$faker->email();

        $this->mailer
            ->expects($this->once())
            ->method('configure')
            ->with($mailParams)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('addAddress')
            ->with($to)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('isHtml')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('subject')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('body')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('send')
            ->willReturn(true);

        $this->mail->check($mailParams, $to);
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testCheckWithTransportFailure(bool $throws)
    {
        $configData = $this->config->getConfigData();

        $mailParams = new MailParams(
            $configData->getMailServer(),
            $configData->getMailPort(),
            $configData->getMailUser(),
            $configData->getMailPass(),
            $configData->getMailSecurity(),
            $configData->getMailFrom(),
            $configData->isMailAuthenabled()
        );

        $to = self::$faker->email();

        $this->mailer
            ->expects($this->once())
            ->method('configure')
            ->with($mailParams)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('addAddress')
            ->with($to)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('isHtml')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('subject')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('body')
            ->willReturn($this->mailer);

        $send = $this->mailer->expects($this->once())->method('send');
        if ($throws) {
            $send->willThrowException(new RuntimeException('test'));
        } else {
            $send->willReturn(false);
        }

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while sending the email');

        $this->mail->check($mailParams, $to);
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testSendWithException()
    {
        $message = new MailMessage();
        $message->setTitle(self::$faker->colorName);
        $message->setDescription([self::$faker->text]);

        $to = self::$faker->email();

        $this->mailer
            ->expects($this->once())
            ->method('addAddress')
            ->with($to)
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('isHtml')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('subject')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('body')
            ->willReturn($this->mailer);

        $this->mailer
            ->expects($this->once())
            ->method('send')
            ->willThrowException(new RuntimeException('test'));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while sending the email');

        $this->mail->send('test', $to, $message);
    }

    #[Test]
    #[TestWith([false, 'Transport returned failure'], 'transport returns false')]
    #[TestWith([true, 'transport code 550'], 'transport throws')]
    public function sensitiveMailReportsSubmissionFailurePrivately(bool $transportThrows, string $diagnostic): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('notify');
        $send = $this->mailer->expects(self::once())->method('send');
        if ($transportThrows) {
            $send->willThrowException(new RuntimeException('Synthetic transport details', 550));
        } else {
            $send->willReturn(false);
        }

        $this->assertSensitiveMailFailure($dispatcher, MailerException::SUBMISSION_FAILED, $diagnostic);
    }

    #[Test]
    public function sensitiveMailKeepsAuditFailureDistinctAfterSubmission(): void
    {
        $this->mailer->expects(self::once())->method('send')->willReturn(true);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('notify')->with('send.mail')
            ->willThrowException(new RuntimeException('Synthetic audit details', 551));

        $this->assertSensitiveMailFailure(
            $dispatcher,
            MailerException::AUDIT_FAILED,
            'Mail audit receiver failed (RuntimeException, code 551)'
        );
    }

    private function assertSensitiveMailFailure(
        EventDispatcherInterface $dispatcher,
        int $code,
        string $diagnostic
    ): void {
        $this->mailer->method('addAddress')->willReturnSelf();
        $this->mailer->method('isHtml')->willReturnSelf();
        $this->mailer->method('subject')->willReturnSelf();
        $this->mailer->method('body')->willReturnSelf();
        $mail = new Mail(
            $this->config,
            $dispatcher,
            $this->context,
            $this->mailer,
            $this->createStub(UriContextInterface::class),
            new MailMessageFormatter()
        );

        try {
            $mail->send('Password Change', 'recipient@example.test', new MailMessage(sensitive: true));
            self::fail('Expected a mail failure');
        } catch (MailerException $failure) {
            self::assertSame($code, $failure->getCode());
            self::assertSame('Error while sending the email', $failure->getMessage());
            self::assertNull($failure->getHint());
            self::assertNull($failure->getPrevious());
            self::assertSame($diagnostic, $failure->getDiagnosticDetail());
        }
    }

    #[Test]
    public function testGetParamsFromConfig()
    {
        $configData = $this->config->getConfigData();
        $out = Mail::getParamsFromConfig($configData);

        $this->assertEquals($configData->getMailServer(), $out->getServer());
        $this->assertEquals($configData->getMailPort(), $out->getPort());
        $this->assertEquals($configData->getMailUser(), $out->getUser());
        $this->assertEquals($configData->getMailPass(), $out->getPass());
        $this->assertEquals($configData->getMailSecurity(), $out->getSecurity());
        $this->assertEquals($configData->getMailFrom(), $out->getFrom());
        $this->assertEquals($configData->isMailAuthenabled(), $out->isMailAuthenabled());
    }

    /**
     * @throws Exception
     */
    protected function buildConfig(): ConfigFileService
    {
        $configData = ConfigDataGenerator::factory()->buildConfigData();
        $configData->setMailServer(self::$faker->domainName());
        $configData->setMailPort(587);
        $configData->setMailUser(self::$faker->userName());
        $configData->setMailPass(self::$faker->password());
        $configData->setMailSecurity('TLS');
        $configData->setMailFrom(self::$faker->email());
        $configData->setMailAuthenabled(self::$faker->boolean());
        $configData->setMailEnabled(true);

        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);

        return $config;
    }


    /**
     * @throws ContextException
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mailer = $this->createMock(MailerInterface::class);
        $this->mailer->method('newMessage')->willReturnSelf();
        $uriContext = $this->createMock(UriContextInterface::class);
        $this->mail = new Mail(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->mailer,
            $uriContext,
            new MailMessageFormatter()
        );
    }
}
