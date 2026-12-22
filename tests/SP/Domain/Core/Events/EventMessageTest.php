<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\Core\Events;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Messages\FormatterInterface;

#[Group('unitary')]
final class EventMessageTest extends TestCase
{
    #[Test]
    public function formatterReceivesTextWithTagsRemovedAndWhitespaceIntact(): void
    {
        $message = EventMessage::build(" <b>A</b><i>B</i>\n &amp; ")
            ->addDetail('<b>Key</b>', "one<!-- hidden -->two\t  three")
            ->addDetail('Count', 3);

        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->expects(self::once())->method('formatDescription')
            ->with([" AB\n &amp; "], true)->willReturn('description');
        $formatter->expects(self::once())->method('formatDetail')
            ->with([['Key', "onetwo\t  three"], ['Count', '3']], false)->willReturn('details');
        self::assertSame('description', $message->getDescription($formatter, true));
        self::assertSame('details', $message->getDetails($formatter));
    }
}
