<?php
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

declare(strict_types=1);

namespace SP\Tests\Domain\Notification\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Core\Messages\EventMessageFormatter;
use SP\Core\Messages\MailMessageFormatter;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\Notification\Services\MailEvent;
use SP\Tests\Generators\ConfigDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Class MailHandlerTest
 */
#[Group('unitary')]
class MailEventTest extends UnitaryTestCase
{

    private MockObject|MailService    $mailService;
    private RequestService|MockObject $requestService;
    private MailEvent $mailEvent;
    private ConfigData                $configData;

    #[Test]
    public function testUpdate()
    {
        $eventMessage = EventMessage::build()
                                    ->addDescription('a_description')
                                    ->addDetail('a_detail', 'a_value')
                                    ->setExtra('email', ['an_email']);

        $event = new Event($this, $eventMessage);

        $this->requestService
            ->expects($this->once())
            ->method('getClientAddress')
            ->with(true)
            ->willReturn(self::$faker->ipv4());

        $this->mailService
            ->expects($this->once())
            ->method('send')
            ->with(
                'a_description',
                ['an_email'],
                self::callback(static function (MailMessage $mailMessage) {
                    $matches = preg_match(
                        '/\na_description<br>a_detail: a_value\n\nPerformed by: [\w.]+ \([\w.]+\)\nIP Address: [\d.]+/',
                        (new MailMessageFormatter())->composeText($mailMessage)
                    );

                    return empty($mailMessage->getTitle())
                           && empty($mailMessage->getFooter())
                           && $matches === 1;
                })
            );

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function testUpdateWithConfiguredEmail()
    {
        $this->configData->setMailRecipients(['an_email']);

        $eventMessage = EventMessage::build()
                                    ->addDescription('a_description')
                                    ->addDetail('a_detail', 'a_value');

        $event = new Event($this, $eventMessage);

        $this->requestService
            ->expects($this->once())
            ->method('getClientAddress')
            ->with(true)
            ->willReturn(self::$faker->ipv4());

        $this->mailService
            ->expects($this->once())
            ->method('send')
            ->with(
                'a_description',
                ['an_email'],
                self::callback(static function (MailMessage $mailMessage) {
                    $matches = preg_match(
                        '/\na_description<br>a_detail: a_value\n\nPerformed by: [\w.]+ \([\w.]+\)\nIP Address: [\d.]+/',
                        (new MailMessageFormatter())->composeText($mailMessage)
                    );

                    return empty($mailMessage->getTitle())
                           && empty($mailMessage->getFooter())
                           && $matches === 1;
                })
            );

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function testUpdateWithNoEmail()
    {
        $eventMessage = EventMessage::build()
                                    ->addDescription('a_description')
                                    ->addDetail('a_detail', 'a_value');

        $event = new Event($this, $eventMessage);

        $this->mailService
            ->expects($this->never())
            ->method('send');

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function testUpdateWithNoDescriptionAndDetails()
    {
        $eventMessage = EventMessage::build()->setExtra('email', ['an_email']);

        $event = new Event($this, $eventMessage);

        $this->requestService
            ->expects($this->once())
            ->method('getClientAddress')
            ->with(true)
            ->willReturn(self::$faker->ipv4());

        $this->mailService
            ->expects($this->once())
            ->method('send')
            ->with(
                'test_a.update',
                ['an_email'],
                self::callback(static function (MailMessage $mailMessage) {
                    $matches = preg_match(
                        '/\nEvent: test_a.update\n\nPerformed by: [\w.]+ \([\w.]+\)\nIP Address: [\d.]+/',
                        (new MailMessageFormatter())->composeText($mailMessage)
                    );

                    return empty($mailMessage->getTitle())
                           && empty($mailMessage->getFooter())
                           && $matches === 1;
                })
            );

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function testUpdateWithEmptyRecipients()
    {
        $eventMessage = EventMessage::build()
                                    ->addDescription('a_description')
                                    ->addDetail('a_detail', 'a_value')
                                    ->setExtra('email', ['an_email', '']);

        $event = new Event($this, $eventMessage);

        $this->requestService
            ->expects($this->once())
            ->method('getClientAddress')
            ->with(true)
            ->willReturn(self::$faker->ipv4());

        $this->mailService
            ->expects($this->once())
            ->method('send')
            ->with(
                'a_description',
                ['an_email'],
                self::callback(static function (MailMessage $mailMessage) {
                    $matches = preg_match(
                        '/\na_description<br>a_detail: a_value\n\nPerformed by: [\w.]+ \([\w.]+\)\nIP Address: [\d.]+/',
                        (new MailMessageFormatter())->composeText($mailMessage)
                    );

                    return empty($mailMessage->getTitle())
                           && empty($mailMessage->getFooter())
                           && $matches === 1;
                })
            );

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function testUpdateWithException()
    {
        $eventMessage = EventMessage::build()
                                    ->addDescription('a_description')
                                    ->addDetail('a_detail', 'a_value')
                                    ->addExtra('email', ['an_email']);

        $event = new Event($this, $eventMessage);

        $this->mailService
            ->expects($this->once())
            ->method('send')
            ->willThrowException(new RuntimeException('test'));

        $this->mailEvent->update('test_a.update', $event);
    }

    #[Test]
    public function nestedMailEventDoesNotStartAnotherSend(): void
    {
        $this->configData->setMailRecipients(['recipient@example.test']);
        $sendEvent = new Event($this, EventMessage::build('Email sent'));
        $subjects = [];
        $this->mailService->method('send')
            ->willReturnCallback(function (string $subject) use (&$subjects, $sendEvent): void {
                $subjects[] = $subject;

                if ($subject === 'Request') {
                    $this->mailEvent->update('send.mail', $sendEvent);
                    throw new RuntimeException('Synthetic transport failure');
                }
            });

        $this->mailEvent->update('request.account', new Event($this, EventMessage::build('Request')));
        $this->mailEvent->update('test_a.update', new Event($this, EventMessage::build('Later event')));

        self::assertSame(['Request', 'Later event'], $subjects);
    }

    #[Test]
    public function testGetEventsString()
    {
        $expected = 'test_a\.|test_b\.|clear\.eventlog|refresh\.masterPassword|update\.masterPassword\.start|update\.masterPassword\.end|request\.account|edit\.user\.password|save\.config\.|create\.tempMasterPassword';
        $out = $this->mailEvent->getEvents();

        $this->assertEquals($expected, $out);
    }

    #[Test]
    public function testGetEventsStringWithNoConfiguredEvents()
    {
        $expected = 'clear\.eventlog|refresh\.masterPassword|update\.masterPassword\.start|update\.masterPassword\.end|request\.account|edit\.user\.password|save\.config\.|create\.tempMasterPassword';

        $this->configData->setMailEvents([]);

        $databaseHandler = new MailEvent(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->mailService,
            $this->requestService,
            new EventMessageFormatter()
        );
        $out = $databaseHandler->getEvents();

        $this->assertEquals($expected, $out);
    }

    protected function buildConfig(): ConfigFileService
    {
        $this->configData = ConfigDataGenerator::factory()->buildConfigData();
        $this->configData->setMailEvents(['test_a.', 'test_b.']);

        $config = $this->createMock(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($this->configData);

        return $config;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailService = $this->createMock(MailService::class);
        $this->requestService = $this->createMock(RequestService::class);

        $this->mailEvent = new MailEvent(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->mailService,
            $this->requestService,
            new EventMessageFormatter()
        );
    }
}
