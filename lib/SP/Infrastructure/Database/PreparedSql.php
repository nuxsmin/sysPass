<?php
/*
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */

declare(strict_types=1);

namespace SP\Infrastructure\Database;

use PDO;
use PDOStatement;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use Throwable;

final readonly class PreparedSql
{
    public function __construct(private EventDispatcherInterface $events)
    {
    }

    /**
     * Observe preparation and execution. The caller owns the connection, cursor and transaction.
     * Supply a fixed operation name defined in code for each observed call.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function execute(
        PDO $connection,
        string $operation,
        #[\SensitiveParameter] string $sql,
        #[\SensitiveParameter] array $parameters
    ): PDOStatement|false {
        return $this->observe('database.query', $operation, static function () use ($connection, $sql, $parameters) {
            $statement = $connection->prepare($sql);

            return $statement !== false && $statement->execute($parameters) ? $statement : false;
        });
    }

    public function commit(PDO $connection, string $operation): bool
    {
        return $this->observe('database.transaction.commit', $operation, $connection->commit(...));
    }

    public function rollBack(PDO $connection, string $operation): bool
    {
        return $this->observe('database.transaction.rollback', $operation, $connection->rollBack(...));
    }

    /**
     * @template T
     * @param callable(): T $run
     * @return T
     */
    private function observe(string $event, string $operation, callable $run): mixed
    {
        $started = hrtime(true);
        $outcome = 'failure';
        try {
            $result = $run();
            $outcome = $result === false ? 'failure' : 'success';

            return $result;
        } finally {
            $elapsed = (hrtime(true) - $started) / 1_000_000.0;
            try {
                $message = EventMessage::build(sprintf('%s outcome=%s elapsed_ms=%.3F', $operation, $outcome, $elapsed));
                $message->setExtra('telemetry', [
                    'operation' => $operation,
                    'elapsed_ms' => $elapsed,
                    'outcome' => $outcome,
                ]);
                $this->events->notify($event, new Event($this, $message));
            } catch (Throwable) {
                // Telemetry must preserve the database result, including after a successful commit.
            }
        }
    }
}
