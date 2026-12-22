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

namespace SP\Tests\Domain\Notification\UseCases;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SP\Core\Messages\EventMessageFormatter;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Notification\Exceptions\NotificationException;
use SP\Domain\Notification\Models\Notification;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\Notification\UseCases\CheckNotificationUseCase;
use SP\Domain\Notification\UseCases\CreateNotificationUseCase;
use SP\Domain\Notification\UseCases\DeleteNotificationUseCase;
use SP\Domain\Notification\UseCases\DeleteNotificationsUseCase;
use SP\Domain\Notification\UseCases\DismissNotificationsUseCase;
use SP\Domain\Notification\UseCases\Dtos\DismissNotificationsCommand;
use SP\Domain\Notification\UseCases\Dtos\CheckNotificationCommand;
use SP\Domain\Notification\UseCases\Dtos\CreateNotificationCommand;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationCommand;
use SP\Domain\Notification\UseCases\Dtos\DeleteNotificationsCommand;
use SP\Domain\Notification\UseCases\Dtos\GetNotificationCommand;
use SP\Domain\Notification\UseCases\Dtos\SearchNotificationsCommand;
use SP\Domain\Notification\UseCases\Dtos\UpdateNotificationCommand;
use SP\Domain\Notification\UseCases\GetNotificationUseCase;
use SP\Domain\Notification\UseCases\SearchNotificationsUseCase;
use SP\Domain\Notification\UseCases\UpdateNotificationUseCase;
use SP\Tests\Generators\NotificationDataGenerator;
use SP\Tests\Stubs\InMemoryEventEmitter;

/**
 * Unit tests for the notification use cases.
 */
#[Group('unitary')]
final class NotificationUseCasesTest extends TestCase
{
    private NotificationService&MockObject $service;
    private InMemoryEventEmitter $eventEmitter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->createMock(NotificationService::class);
        $this->eventEmitter = new InMemoryEventEmitter();
    }

    #[Test]
    public function createStoresTheNotification(): void
    {
        $this->service->method('create')->willReturn(9);

        $result = (new CreateNotificationUseCase($this->service, $this->eventEmitter))
            ->execute(new CreateNotificationCommand(NotificationDataGenerator::factory()->buildNotification()));

        self::assertSame(9, $result->id);
        self::assertEvent('create.notification', 'Notification created');
    }

    #[Test]
    public function updateSavesTheNotification(): void
    {
        $this->service->method('update')->willReturn(9);

        $result = (new UpdateNotificationUseCase($this->service, $this->eventEmitter))
            ->execute(new UpdateNotificationCommand(NotificationDataGenerator::factory()->buildNotification()));

        self::assertSame(9, $result->id);
        self::assertEvent('edit.notification', 'Notification updated');
    }

    #[Test]
    public function globalRemovalAuditsOnlyTheSuccessfulItem(): void
    {
        $this->service->expects($this->once())->method('remove')->with(9)->willReturn(true);

        $result = (new DeleteNotificationUseCase($this->service, $this->eventEmitter))
            ->execute(new DeleteNotificationCommand(9));

        self::assertSame(9, $result->id);
        self::assertEvent('delete.notification', "Notification deleted\nNotification: 9");
    }

    #[Test]
    public function globalRemovalUsesStableErrorsWithoutExposingStorageFailures(): void
    {
        $this->service->method('remove')->willReturnCallback(static function (int $id): bool {
            if ($id === 2) {
                throw QueryException::error('Storage details');
            }

            return false;
        });
        $useCase = new DeleteNotificationUseCase($this->service, $this->eventEmitter);
        foreach ([
            1 => [72001, 'Notification not found'],
            2 => [72002, 'Error while deleting the notification'],
        ] as $id => [$code, $key]) {
            try {
                $useCase->execute(new DeleteNotificationCommand($id));
                self::fail('Removal should have failed');
            } catch (NotificationException $error) {
                self::assertSame($code, $error->getCode());
                self::assertSame($key, $error->getMessage());
                self::assertNull($this->eventEmitter->getLastEvent());
            }
        }
    }

    #[Test]
    public function batchRemovalAuditsOnlySuccessfulItemsOnce(): void
    {
        $this->service->expects(self::exactly(3))->method('remove')->willReturn(true, false, true);

        $result = (new DeleteNotificationsUseCase($this->service, $this->eventEmitter))
            ->execute(new DeleteNotificationsCommand([1, 2, 1, 3]));

        self::assertSame([1, 3], $result->ids);
        self::assertEvent('delete.notification.selection', "Notifications deleted\nNotification: 1, 3");
    }

    #[Test]
    public function dismissalPreservesSuccessfulItemsAcrossWriteFailure(): void
    {
        $this->service->expects(self::exactly(3))->method('dismiss')->willReturnCallback(static function (int $id) {
            if ($id === 2) {
                throw \SP\Domain\Core\Exceptions\QueryException::error('Write failed');
            }

            return true;
        });
        $this->service->expects(self::never())->method('remove');
        $result = (new DismissNotificationsUseCase($this->service, $this->eventEmitter))
            ->execute(new DismissNotificationsCommand([1, 2, 1, 3]));

        self::assertSame([1, 3], $result->ids);
        self::assertEvent('dismiss.notification.selection', "Notifications dismissed\nNotification: 1, 3");
    }

    #[Test]
    public function noChangesEmitNoSuccessEvent(): void
    {
        $result = (new DismissNotificationsUseCase($this->service, $this->eventEmitter))
            ->execute(new DismissNotificationsCommand([8]));

        self::assertSame([], $result->ids);
        self::assertNull($this->eventEmitter->getLastEvent());
    }

    #[Test]
    public function checkMarksTheNotificationAsRead(): void
    {
        $this->service->expects($this->once())->method('setCheckedById')->with(9);

        $result = (new CheckNotificationUseCase($this->service, $this->eventEmitter))
            ->execute(new CheckNotificationCommand(9));

        self::assertSame(9, $result->id);
        self::assertEvent('check.notification', "Notification read\nNotification: 9");
    }

    #[Test]
    public function getReturnsTheNotification(): void
    {
        $notification = NotificationDataGenerator::factory()->buildNotification();
        $this->service->method('getById')->willReturn($notification);

        $result = (new GetNotificationUseCase($this->service))
            ->execute(new GetNotificationCommand(9));

        self::assertSame($notification, $result->notification);
    }

    #[Test]
    public function searchReturnsTheNotifications(): void
    {
        $this->service->expects(self::once())->method('search')->willReturn(QueryResult::withTotalNumRows([], 6));

        $result = (new SearchNotificationsUseCase($this->service))
            ->execute(new SearchNotificationsCommand(new ItemSearchDto()));

        self::assertSame([], $result->notifications);
        self::assertSame(6, $result->total);
        self::assertSame(0, $result->start);
    }

    #[Test]
    public function searchResetsTheOffsetWhenNoNotificationsRemain(): void
    {
        $this->service->expects(self::once())->method('search')->willReturn(QueryResult::withTotalNumRows([], 0));

        $result = (new SearchNotificationsUseCase($this->service))
            ->execute(new SearchNotificationsCommand(new ItemSearchDto('Review', 4, 2)));

        self::assertSame([], $result->notifications);
        self::assertSame(0, $result->start);
    }

    #[Test]
    public function searchReturnsTheLastRemainingPageAndEffectiveOffset(): void
    {
        $notice = NotificationDataGenerator::factory()->buildNotification();
        $this->service->expects(self::exactly(2))->method('search')
            ->willReturnCallback(static function (ItemSearchDto $search) use ($notice): QueryResult {
                self::assertSame('Review', $search->getSeachString());
                self::assertSame(2, $search->getLimitCount());
                return QueryResult::withTotalNumRows($search->getLimitStart() === 2 ? [$notice] : [], 3);
            });

        $result = (new SearchNotificationsUseCase($this->service))
            ->execute(new SearchNotificationsCommand(new ItemSearchDto('Review', 4, 2)));

        self::assertCount(1, $result->notifications);
        self::assertSame(2, $result->start);
        self::assertSame(3, $result->total);
    }

    private function assertEvent(string $name, string $text): void
    {
        $event = $this->eventEmitter->getLastEvent();

        self::assertNotNull($event);
        self::assertSame($name, $event['name']);
        self::assertSame($text, (new EventMessageFormatter())->composeText($event['message']));
    }
}
