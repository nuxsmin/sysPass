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

declare(strict_types=1);

namespace SP\Tests;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Assert;
use SP\Domain\Core\Exceptions\DatabaseException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\ServiceException;

/**
 *
 */
trait DatabaseTrait
{
    protected static bool $loadFixtures = false;
    private static ?PDO $conn = null;

    protected static function getRowCount(string $table): int
    {
        if (!self::$conn) {
            self::setConnection();
        }

        $sql = sprintf('SELECT count(*) FROM `%s`', $table);

        return (int)self::$conn->query($sql)->fetchColumn();
    }

    protected static function fetchValue(string $sql): mixed
    {
        if (!self::$conn) {
            self::setConnection();
        }

        return self::$conn->query($sql)->fetchColumn();
    }

    protected static function assertServiceLockWaitTimeout(ServiceException $exception): void
    {
        $queryError = $exception->getPrevious();
        Assert::assertInstanceOf(QueryException::class, $queryError);
        self::assertQueryLockWaitTimeout($queryError);
    }

    protected static function assertQueryLockWaitTimeout(QueryException $exception): void
    {
        $databaseError = $exception->getPrevious();
        Assert::assertInstanceOf(PDOException::class, $databaseError);
        Assert::assertSame(1205, $databaseError->errorInfo[1] ?? null);
    }

    protected static function probeLock(PDO $connection, PDOStatement $statement, int $groupId): ?int
    {
        $connection->beginTransaction();
        try {
            $statement->execute([$groupId]);
            return null;
        } catch (PDOException $exception) {
            return (int)($exception->errorInfo[1] ?? 0);
        } finally {
            $connection->rollBack();
        }
    }

    protected static function assertProtectedGroupReferenceUnlocked(
        PDO $connection,
        PDOStatement $lockingRead,
        int $groupId
    ): void {
        $connection->beginTransaction();
        try {
            $lockingRead->execute([$groupId]);
            Assert::assertSame([$groupId], $lockingRead->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $connection->rollBack();
        }
    }

    /** @return array<string, PDOStatement> */
    protected static function prepareEmptyGroupReferenceProbes(PDO $connection): array
    {
        return [
            'Primary user group' => $connection->prepare('UPDATE User SET userGroupId = ? WHERE id = 4'),
            'Account sharing' => $connection->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId) VALUES (1, ?)'),
            'Account ownership' => $connection->prepare('UPDATE Account SET userGroupId = ? WHERE id = 1'),
            'Secondary membership' => $connection->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (3, ?)'),
            'Item preset' => $connection->prepare(
                "INSERT INTO ItemPreset (type, userGroupId, hash) VALUES ('account', ?, 'synthetic-group-gap')"
            ),
            'Account history' => $connection->prepare('UPDATE AccountHistory SET userGroupId = ? WHERE id = 3'),
        ];
    }

    protected static function markGroupDeletionTransaction(PDO $connection): void
    {
        Assert::assertTrue($connection->inTransaction(), 'Usage reads must run inside the request transaction');
        $connection->exec('SAVEPOINT test_group_deletion_usage');
    }

    protected static function assertGroupDeletionTransactionContinues(PDO $connection): void
    {
        Assert::assertTrue($connection->inTransaction(), 'Cleanup must finish inside the request transaction');
        // A commit or full rollback discards the savepoint even if another transaction begins.
        $connection->exec('RELEASE SAVEPOINT test_group_deletion_usage');
    }

    /** @param array<string, PDOStatement> $probes */
    protected static function assertEmptyGroupReferenceWrites(
        PDO $connection,
        array $probes,
        int $groupId,
        ?int $expectedError
    ): void {
        $foreignKeyChecks = (int)$connection->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn();
        // Isolate contention on the reference range from the deleted parent row.
        // The probe connection rolls back every write, including successful writes after commit.
        $connection->exec('SET SESSION foreign_key_checks = 0');
        try {
            $phase = $expectedError === null ? 'after commit' : 'through cleanup';
            foreach ($probes as $reference => $statement) {
                Assert::assertSame(
                    $expectedError,
                    self::probeLock($connection, $statement, $groupId),
                    "$reference reference range $phase"
                );
            }
        } finally {
            $connection->exec('SET SESSION foreign_key_checks = ' . $foreignKeyChecks);
        }
    }

    protected static function setConnection(): void
    {
        if (!self::$conn) {
            try {
                self::$conn = getDbHandler()->getConnection();
            } catch (DatabaseException $e) {
                processException($e);

                exit(1);
            }
        }
    }

    protected static function loadFixtures(): void
    {
        // In-process requests can leave cyclic containers holding request-scoped
        // database locks until PHP collects them. Release them before TRUNCATE.
        gc_collect_cycles();

        $dbServer = getenv('DB_SERVER');
        $dbUser = getenv('DB_USER');
        $dbPass = getenv('DB_PASS');
        $dbName = getenv('DB_NAME');

        foreach (FIXTURE_FILES as $file) {
            if (!is_readable($file)) {
                error_log(sprintf('Cannot read fixtures from: %s', $file));

                exit(1);
            }

            $cmd = ['mysql', '-h', (string)$dbServer, '-u', (string)$dbUser, (string)$dbName];
            $environment = getenv();
            $environment['MYSQL_PWD'] = (string)$dbPass;

            $process = proc_open(
                $cmd,
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w']
                ],
                $pipes,
                null,
                $environment
            );

            if (is_resource($process) === false) {
                error_log(sprintf('Cannot run command: %s', $cmd));

                exit(1);
            }

            fwrite($pipes[0], file_get_contents($file) ?: '');
            fclose($pipes[0]);

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);

            fclose($pipes[1]);
            fclose($pipes[2]);

            $res = proc_close($process);

            if ($res !== 0) {
                /** @noinspection ForgottenDebugOutputInspection */
                error_log(sprintf('Cannot load fixtures from: %s', $file));
                /** @noinspection ForgottenDebugOutputInspection */
                error_log('Failed to execute mysql fixture loader');
                /** @noinspection ForgottenDebugOutputInspection */
                error_log($stderr ?: $stdout);

                exit(1);
            }

            printf('Fixtures loaded from: %s' . PHP_EOL, $file);
        }
    }

    protected static function truncateTable(string $table): void
    {
        if (!self::$conn) {
            self::setConnection();
        }

        $sql = sprintf('TRUNCATE TABLE `%s`', $table);

        self::$conn->exec($sql);
    }
}
