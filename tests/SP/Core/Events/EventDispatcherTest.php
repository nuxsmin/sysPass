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

namespace SP\Tests\Core\Events;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Events\Event;
use SP\Core\Events\EventDispatcher;
use SP\Domain\Core\Events\EventReceiver;
use SP\Tests\UnitaryTestCase;

/**
 * Class EventDispatcherTest
 *
 */
#[Group('unitary')]
class EventDispatcherTest extends UnitaryTestCase
{
    private const VALID_EVENTS = 'test|foo.bar.event';
    private EventReceiver|MockObject $eventReceiver;
    private EventDispatcher          $eventDispatcher;

    public static function eventNameProvider(): array
    {
        return [
            ['test'],
            ['foo.bar.event']
        ];
    }

    #[Test]
    public function testAttach()
    {
        $this->eventDispatcher->attach($this->eventReceiver);

        self::assertTrue($this->eventDispatcher->has($this->eventReceiver));
    }

    #[Test]
    public function testDetach()
    {
        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->detach($this->eventReceiver);

        self::assertFalse($this->eventDispatcher->has($this->eventReceiver));
    }

    /**
     * @param string $eventName
     */
    #[DataProvider('eventNameProvider')]
    #[Test]
    public function testNotify(string $eventName)
    {
        $event = new Event($this);

        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn(self::VALID_EVENTS);

        $this->eventReceiver->expects(self::once())
                            ->method('update')
                            ->with($eventName, $event);

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify($eventName, $event);
    }

    #[Test]
    public function testNotifyWithWildcard()
    {
        $event = new Event($this);

        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn('*');

        $this->eventReceiver->expects(self::once())
                            ->method('update')
                            ->with('test', $event);

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify('test', $event);
    }

    #[Test]
    public function testNotifyWithInvalidEvent()
    {
        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn('anotherEvent');

        $this->eventReceiver->expects(self::never())
                            ->method('update');

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify('test', new Event($this));
    }

    #[Test]
    public function nestedNotificationDoesNotSkipLaterReceivers(): void
    {
        $outerEvent = new Event($this);
        $nestedEvent = new Event($this);
        $calls = [];

        $this->eventReceiver->method('getEvents')->willReturn('outer');
        $this->eventReceiver->expects(self::once())
            ->method('update')
            ->with('outer', $outerEvent)
            ->willReturnCallback(function () use (&$calls, $nestedEvent): void {
                $calls[] = 'outer before nested';
                $this->eventDispatcher->notify('nested', $nestedEvent);
                $calls[] = 'outer after nested';
            });

        $nestedReceiver = $this->createMock(EventReceiver::class);
        $nestedReceiver->method('getEvents')->willReturn('nested');
        $nestedReceiver->expects(self::once())
            ->method('update')
            ->with('nested', $nestedEvent)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'nested';
            });

        $laterReceiver = $this->createMock(EventReceiver::class);
        $laterReceiver->method('getEvents')->willReturn('outer');
        $laterReceiver->expects(self::once())
            ->method('update')
            ->with('outer', $outerEvent)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'later outer receiver';
            });

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->attach($nestedReceiver);
        $this->eventDispatcher->attach($laterReceiver);
        $this->eventDispatcher->notify('outer', $outerEvent);

        self::assertSame(['outer before nested', 'nested', 'outer after nested', 'later outer receiver'], $calls);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventReceiver = $this->createMock(EventReceiver::class);

        $this->eventDispatcher = new EventDispatcher();
    }

}
