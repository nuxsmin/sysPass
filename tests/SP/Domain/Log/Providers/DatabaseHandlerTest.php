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

namespace SP\Tests\Domain\Log\Providers;

use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Core\Messages\EventMessageFormatter;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Log\Providers\DatabaseHandler;
use SP\Domain\Security\Models\Eventlog;
use SP\Domain\Security\Ports\EventlogService;
use SP\Tests\Generators\ConfigDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Class DatabaseHandlerTest
 */
#[Group('unitary')]
class DatabaseHandlerTest extends UnitaryTestCase
{
    private MockObject|EventlogService   $eventLogService;
    private MockObject|LanguageInterface $language;
    private DatabaseHandler              $databaseHandler;
    private ConfigData                   $configData;

    #[Test]
    public function testGetEventsString()
    {
        $expected = 'test_a\.|test_b\.|upgrade\.|acl\.deny|plugin\.load\.error|show\.authToken|clear\.eventlog|clear\.track|refresh\.masterPassword|update\.masterPassword\.start|update\.masterPassword\.end|request\.account|edit\.user\.password|save\.config\.|create\.tempMasterPassword|run\.import\.start|run\.import\.end';
        $out = $this->databaseHandler->getEvents();

        $this->assertEquals($expected, $out);
    }

    #[Test]
    public function testGetEventsStringWithNoConfiguredEvents()
    {
        $expected = 'upgrade\.|acl\.deny|plugin\.load\.error|show\.authToken|clear\.eventlog|clear\.track|refresh\.masterPassword|update\.masterPassword\.start|update\.masterPassword\.end|request\.account|edit\.user\.password|save\.config\.|create\.tempMasterPassword|run\.import\.start|run\.import\.end';

        $this->configData->setLogEvents([]);

        $databaseHandler = $this->createHandler(new EventMessageFormatter());
        $out = $databaseHandler->getEvents();

        $this->assertEquals($expected, $out);
    }

    /**
     * @throws InvalidClassException
     */
    #[Test]
    public function testUpdate()
    {
        $eventMessage = EventMessage::build()->addDescription('a_description')->addDetail('a_detail', 'a_value');
        $event = new Event($this, $eventMessage);

        $this->language
            ->expects($this->once())
            ->method('setAppLocales');

        $this->eventLogService
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (Eventlog $eventlog) use ($eventMessage) {
                    return $eventlog->getDescription() === (new EventMessageFormatter())->composeText($eventMessage)
                           && $eventlog->getAction() === 'test_a.update'
                           && $eventlog->getLevel() == 'INFO';
                })
            );

        $this->language
            ->expects($this->once())
            ->method('unsetAppLocales');

        $this->databaseHandler->update('test_a.update', $event);
    }

    /**
     * @throws InvalidClassException
     */
    #[Test]
    public function testUpdateWithNoEventMessage()
    {
        $event = new Event($this);

        $this->language
            ->expects($this->once())
            ->method('setAppLocales');

        $this->eventLogService
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (Eventlog $eventlog) {
                    return $eventlog->getDescription() === null
                           && $eventlog->getAction() === 'test_a.update'
                           && $eventlog->getLevel() == 'INFO';
                })
            );

        $this->language
            ->expects($this->once())
            ->method('unsetAppLocales');

        $this->databaseHandler->update('test_a.update', $event);
    }

    public static function resourceEvents(): iterable
    {
        yield 'Web tag' => [true, 'create.tag', 'Name', true];
        yield 'Web category' => [true, 'create.category', 'Category', true];
        yield 'Web client' => [true, 'create.client', 'Client', true];
        yield 'Web account create or copy' => [true, 'create.account', 'Account', true];
        yield 'Web account create or copy client' => [true, 'create.account', 'Client', true];
        yield 'Web account edit' => [true, 'edit.account', 'Account', true];
        yield 'Web account edit client' => [true, 'edit.account', 'Client', true];
        yield 'Web account delete' => [true, 'delete.account', 'Account', true];
        yield 'Web account delete client' => [true, 'delete.account', 'Client', true];
        yield 'Web account delete other detail' => [true, 'delete.account', 'Name', false];
        yield 'Web account delete selection' => [true, 'delete.account.selection', 'Account', false];
        yield 'API account delete name' => [false, 'delete.account', 'Name', false];
        yield 'API account delete client' => [false, 'delete.account', 'Client', false];
        yield 'Web account other detail' => [true, 'create.account', 'Name', false];
        yield 'Web account restore' => [true, 'edit.account.restore', 'Account', true];
        yield 'Web account restore client' => [true, 'edit.account.restore', 'Client', true];
        yield 'Web account restore other detail' => [true, 'edit.account.restore', 'Name', false];
        yield 'Web account history manager restore' => [true, 'restore.accountHistory', 'Data', false];
        yield 'API account restore' => [false, 'edit.account.restore', 'Account', false];
        yield 'API account restore client' => [false, 'edit.account.restore', 'Client', false];
        yield 'Web upload type' => [true, 'upload.accountFile', 'Type', false];
        yield 'Web upload size' => [true, 'upload.accountFile', 'Size', false];
        yield 'Web download file' => [true, 'download.accountFile', 'File', true];
        yield 'Web preview file' => [true, 'show.accountFile', 'File', true];
        yield 'Web delete file' => [true, 'delete.accountFile', 'File', false];
        yield 'API download file' => [false, 'download.accountFile', 'File', false];
        yield 'API preview file' => [false, 'show.accountFile', 'File', false];
        yield 'API upload file' => [false, 'upload.accountFile', 'File', false];
        yield 'API upload account' => [false, 'upload.accountFile', 'Account', false];
        yield 'API upload client' => [false, 'upload.accountFile', 'Client', false];
        yield 'Web account bulk edit' => [true, 'edit.account.bulk', 'Client', false];
        yield 'API account create' => [false, 'create.account', 'Account', false];
        yield 'API account edit client' => [false, 'edit.account', 'Client', false];
        yield 'Web tag edit' => [true, 'edit.tag', 'Name', true];
        yield 'Web category edit' => [true, 'edit.category', 'Category', true];
        yield 'Web client edit' => [true, 'edit.client', 'Client', false];
        yield 'Web custom field' => [true, 'create.customField', 'Field', true];
        yield 'Web custom field edit' => [true, 'edit.customField', 'Field', true];
        yield 'Web user group' => [true, 'create.userGroup', 'Name', true];
        yield 'Web user group edit' => [true, 'edit.userGroup', 'Name', true];
        yield 'Web user profile' => [true, 'create.userProfile', 'Name', true];
        yield 'Web user profile edit' => [true, 'edit.userProfile', 'Name', true];
        yield 'Web user' => [true, 'create.user', 'User', true];
        yield 'Web user edit' => [true, 'edit.user', 'User', true];
        yield 'Web user edit other detail' => [true, 'edit.user', 'Name', false];
        yield 'Web user password edit' => [true, 'edit.user.pass', 'User', false];
        yield 'Web user profile edit other detail' => [true, 'edit.userProfile', 'Field', false];
        yield 'Web user profile deletion' => [true, 'delete.userProfile', 'Name', false];
        yield 'Web custom field other detail' => [true, 'create.customField', 'Name', false];
        yield 'Web user group edit other detail' => [true, 'edit.userGroup', 'Field', false];
        yield 'Web category deletion' => [true, 'delete.category', 'Category', false];
        yield 'Web tag edit other detail' => [true, 'edit.tag', 'Category', false];
        yield 'Web category edit other detail' => [true, 'edit.category', 'Name', false];
        yield 'API tag' => [false, 'create.tag', 'Name', false];
        yield 'API tag edit' => [false, 'edit.tag', 'Name', false];
        yield 'API category edit' => [false, 'edit.category', 'Category', false];
        yield 'API custom field' => [false, 'create.customField', 'Field', false];
        yield 'API custom field edit' => [false, 'edit.customField', 'Field', false];
        yield 'API user group' => [false, 'create.userGroup', 'Name', false];
        yield 'API user group edit' => [false, 'edit.userGroup', 'Name', false];
        yield 'API user profile' => [false, 'create.userProfile', 'Name', false];
        yield 'API user profile edit' => [false, 'edit.userProfile', 'Name', false];
        yield 'API user' => [false, 'create.user', 'User', false];
        yield 'API user edit' => [false, 'edit.user', 'User', false];
        yield 'other event' => [true, 'create.other', 'Name', false];
        yield 'other detail' => [true, 'create.tag', 'Other', false];
    }

    #[Test]
    #[DataProvider('resourceEvents')]
    public function testEnteredNameOnlyInSupportedWebAuditDetails(
        bool $web,
        string $action,
        string $key,
        bool $decode
    ): void {
        $formatter = new EventMessageFormatter($web);
        $handler = $this->createHandler($formatter);
        $entered = 'A & <b>É</b> &lt; &#65; "North"';
        $stored = 'A &amp; &lt;b&gt;É&lt;/b&gt; &amp;lt; &amp;#65; "North"';
        $message = EventMessage::build('Added &amp; saved')->addDetail($key, $stored)->addDetail('ID', 23);
        $original = $formatter->composeText($message);
        $expected = "Added &amp; saved\n$key: " . ($decode ? $entered : $stored) . "\nID: 23";
        $this->language->expects(self::once())->method('unsetAppLocales');
        $this->eventLogService->expects(self::once())->method('create')
            ->with(self::callback(static fn(Eventlog $row): bool =>
                $row->getDescription() === $expected && $row->getAction() === $action
            ));

        $handler->update($action, new Event($this, $message));

        self::assertSame("Added &amp; saved\n$key: $stored\nID: 23", $original);
        self::assertSame($original, $formatter->composeText($message));
    }

    public static function webAttachmentFilenameEvents(): iterable
    {
        yield 'upload' => ['upload.accountFile', 'File saved'];
        yield 'download' => ['download.accountFile', 'File downloaded'];
        yield 'preview' => ['show.accountFile', 'File viewed'];
    }

    #[Test]
    #[DataProvider('webAttachmentFilenameEvents')]
    public function webAttachmentFilenameReversesOneLayerOfEscapingOnlyInTheDatabaseLog(
        string $action,
        string $description
    ): void
    {
        $formatter = new EventMessageFormatter(true);
        $handler = $this->createHandler($formatter);
        $name = "O'Brien \"É\" & <a> &lt; &quot; &#039;.txt";
        $escaped = htmlspecialchars($name, ENT_QUOTES);
        $message = EventMessage::build($description)->addDetail('File', $escaped);
        $this->language->expects(self::once())->method('unsetAppLocales');
        $this->eventLogService->expects(self::once())->method('create')
            ->willReturnCallback(static function (Eventlog $row) use ($name, $action, $description): int {
                self::assertSame($action, $row->getAction());
                self::assertSame("$description\nFile: $name", $row->getDescription());

                return 1;
            });

        $handler->update($action, new Event($this, $message));

        self::assertSame("$description\nFile: $escaped", $formatter->composeText($message));
    }

    public static function mixedAccountNames(): iterable
    {
        yield 'upload with legacy client' => [
            'upload.accountFile',
            'File saved',
            'Account &amp; Co &amp;lt; &amp;quot;',
            'Legacy & Co &lt;',
            "File saved\nAccount: Account & Co &lt; &quot;\nClient: Legacy & Co &lt;",
        ];
        yield 'upload with legacy account' => [
            'upload.accountFile',
            'File saved',
            'Legacy & Co &amp;',
            'Client &amp; Co &amp;#65;',
            "File saved\nAccount: Legacy & Co &amp;\nClient: Client & Co &#65;",
        ];
        yield 'restore with legacy client' => [
            'edit.account.restore',
            'Account restored',
            'Revision &amp; Co &amp;amp; &amp;lt;',
            'Legacy & Co &lt;',
            "Account restored\nAccount: Revision & Co &amp; &lt;\nClient: Legacy & Co &lt;",
        ];
        yield 'restore with legacy account' => [
            'edit.account.restore',
            'Account restored',
            'Legacy & Co &amp;',
            'Client &amp; Co &amp;#65;',
            "Account restored\nAccount: Legacy & Co &amp;\nClient: Client & Co &#65;",
        ];
        yield 'edit with legacy client' => [
            'edit.account',
            'Account updated',
            'Resaved &amp;amp; &amp;lt;',
            'Legacy & Co &lt; &#65;',
            "Account updated\nAccount: Resaved &amp; &lt;\nClient: Legacy & Co &lt; &#65;",
        ];
        yield 'create with legacy account' => [
            'create.account',
            'Account created',
            'Legacy & Co &amp;',
            'Client &amp; Co',
            "Account created\nAccount: Legacy & Co &amp;\nClient: Client & Co",
        ];
        yield 'delete with legacy account' => [
            'delete.account',
            'Account removed',
            'Legacy & Co &lt;',
            'Client &amp; Co &amp;amp;',
            "Account removed\nAccount: Legacy & Co &lt;\nClient: Client & Co &amp;",
        ];
    }

    #[Test]
    #[DataProvider('mixedAccountNames')]
    public function accountAuditChecksEachStoredNameIndependently(
        string $action,
        string $title,
        string $account,
        string $client,
        string $expected
    ): void {
        $handler = $this->createHandler(new EventMessageFormatter(true));
        $this->language->expects(self::once())->method('unsetAppLocales');
        $this->eventLogService->expects(self::once())->method('create')
            ->willReturnCallback(static function (Eventlog $row) use ($action, $expected): int {
                self::assertSame($action, $row->getAction());
                self::assertSame($expected, $row->getDescription());

                return 1;
            });

        $message = EventMessage::build($title)
            ->addDetail('Account', $account)
            ->addDetail('Client', $client);

        $handler->update($action, new Event($this, $message));
    }

    public static function throwableEvents(): iterable
    {
        yield 'domain exception with hint' => [new Event(SPException::error('sample', 'detail'))];
        yield 'domain exception without hint' => [new Event(SPException::warning('sample'))];
        yield 'runtime exception' => [new Event(new RuntimeException('sample'))];
        yield 'chained exception' => [new Event(new RuntimeException('outer', 42, new RuntimeException('inner')))];
        yield 'PHP error' => [new Event(new Error('sample'))];
        yield 'additional event message' => [new Event(new Error('sample'), EventMessage::build('detail'))];
    }

    #[Test]
    #[DataProvider('throwableEvents')]
    public function throwableEventsKeepTheActionAndErrorLevelWithoutADescription(Event $event): void
    {
        $this->language
            ->expects($this->once())
            ->method('setAppLocales');

        $this->eventLogService
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (Eventlog $eventlog) {
                    return $eventlog->getDescription() === null
                           && $eventlog->getAction() === 'test_a.update'
                           && $eventlog->getLevel() === 'ERROR';
                })
            );

        $this->language
            ->expects($this->once())
            ->method('unsetAppLocales');

        $this->databaseHandler->update('test_a.update', $event);
    }

    /**
     * @throws InvalidClassException
     */
    #[Test]
    public function testUpdateWithException()
    {
        $this->language
            ->expects($this->once())
            ->method('setAppLocales');

        $this->eventLogService
            ->expects($this->once())
            ->method('create')
            ->willThrowException(new RuntimeException('test'));

        $this->language
            ->expects($this->once())
            ->method('unsetAppLocales');

        $this->databaseHandler->update('test_a.update', new Event($this));
    }

    protected function buildConfig(): ConfigFileService
    {
        $this->configData = ConfigDataGenerator::factory()->buildConfigData();
        $this->configData->setLogEvents(['test_a.', 'test_b.']);

        $config = self::createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($this->configData);

        return $config;
    }


    protected function setUp(): void
    {
        parent::setUp();

        $this->eventLogService = $this->createMock(EventlogService::class);
        $this->language = $this->createMock(LanguageInterface::class);

        $this->databaseHandler = $this->createHandler(new EventMessageFormatter());
    }

    private function createHandler(EventMessageFormatter $formatter): DatabaseHandler
    {
        return new DatabaseHandler(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->eventLogService,
            $this->language,
            $formatter
        );
    }
}
