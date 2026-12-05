<?php
/*
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */

declare(strict_types=1);

namespace SP\Tests\Infrastructure\Database;

use Error;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Messages\FormatterInterface;
use SP\Infrastructure\Database\PreparedSql;

#[Group('unitary')]
final class PreparedSqlTest extends TestCase
{
    #[Test]
    public function observesSuccessfulStatementOnTheSuppliedConnection(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with(['synthetic bound value'])->willReturn(true);
        $connection = $this->createMock(PDO::class);
        $connection->expects(self::once())->method('prepare')->with('SELECT ?')->willReturn($statement);
        $connection->expects(self::never())->method('beginTransaction');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollBack');

        $observed = [];
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('notify')->willReturnCallback(
            static function (string $name, Event $event) use (&$observed): void {
                $observed = [$name, $event];
            }
        );

        self::assertSame($statement, (new PreparedSql($events))->execute(
            $connection,
            'example.read',
            'SELECT ?',
            ['synthetic bound value']
        ));
        self::assertSame('database.query', $observed[0]);
        $this->assertTelemetry($observed[1], 'example.read', 'success');
    }

    #[Test]
    public function recordsDriverFailureEvenWhenTheObserverThrows(): void
    {
        $failure = new PDOException('synthetic driver diagnostic');
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willThrowException($failure);
        $connection = $this->createStub(PDO::class);
        $connection->method('prepare')->willReturn($statement);

        $observed = [];
        $sql = $this->withThrowingObserver($observed);
        try {
            $sql->execute($connection, 'example.write', 'INSERT INTO example VALUES (?)', ['synthetic secret']);
            self::fail('Expected the PDO exception');
        } catch (PDOException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertCount(1, $observed);
        self::assertSame('database.query', $observed[0][0]);
        $this->assertTelemetry($observed[0][1], 'example.write', 'failure');
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function distinguishesTransactionOutcomesAndPreservesResultsWhenTheObserverThrows(
        bool $committed,
        bool $rolledBack
    ): void
    {
        $connection = $this->createMock(PDO::class);
        $connection->expects(self::once())->method('commit')->willReturn($committed);
        $connection->expects(self::once())->method('rollBack')->willReturn($rolledBack);

        $observed = [];
        $sql = $this->withThrowingObserver($observed, 2);
        self::assertSame($committed, $sql->commit($connection, 'example.transaction'));
        self::assertSame($rolledBack, $sql->rollBack($connection, 'example.transaction'));

        self::assertSame(['database.transaction.commit', 'database.transaction.rollback'], array_column($observed, 0));
        $this->assertTelemetry($observed[0][1], 'example.transaction', $committed ? 'success' : 'failure');
        $this->assertTelemetry($observed[1][1], 'example.transaction', $rolledBack ? 'success' : 'failure');
    }

    private function withThrowingObserver(array &$observed, int $calls = 1): PreparedSql
    {
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::exactly($calls))->method('notify')->willReturnCallback(
            static function (string $name, Event $event) use (&$observed): never {
                $observed[] = [$name, $event];
                throw new Error('synthetic observer failure');
            }
        );

        return new PreparedSql($events);
    }

    private function assertTelemetry(Event $event, string $operation, string $outcome): void
    {
        $message = $event->getEventMessage();
        $data = $message->getExtra('telemetry');
        self::assertSame(['operation', 'elapsed_ms', 'outcome'], array_keys($data));
        self::assertSame($operation, $data['operation']);
        self::assertIsFloat($data['elapsed_ms']);
        self::assertGreaterThanOrEqual(0, $data['elapsed_ms']);
        self::assertSame($outcome, $data['outcome']);
        $formatter = $this->createStub(FormatterInterface::class);
        $formatter->method('formatDescription')->willReturnCallback(static fn(array $lines): string => implode(' ', $lines));
        self::assertSame(
            sprintf('%s outcome=%s elapsed_ms=%.3F', $operation, $outcome, $data['elapsed_ms']),
            $message->getDescription($formatter, false)
        );
        self::assertSame(0, $message->getDetailsCounter());
    }
}
