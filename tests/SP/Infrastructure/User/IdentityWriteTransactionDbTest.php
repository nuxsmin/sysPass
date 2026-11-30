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

namespace SP\Tests\Infrastructure\User;

use PDOException;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Infrastructure\Database\QueryData;
use SP\Infrastructure\User\IdentityWriteTransaction;
use SP\Tests\DatabaseRepositoryTestCase;

use function SP\Tests\getDbHandler;

#[Group('integration')]
final class IdentityWriteTransactionDbTest extends DatabaseRepositoryTestCase
{
    /** @return array<string, array{string, string, int, string}> */
    public static function lockedReads(): array
    {
        return [
            'user row' => ['User', 'id', 3, "UPDATE User SET notes = 'Synthetic transaction check' WHERE id = 3"],
            'profile row' => ['UserProfile', 'id', 3, "UPDATE UserProfile SET name = 'Synthetic transaction check' WHERE id = 3"],
            'group row' => ['UserGroup', 'id', 3, "UPDATE UserGroup SET name = 'Synthetic transaction check' WHERE id = 3"],
            'membership set' => [
                'UserToUserGroup', 'userGroupId', 3,
                'INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (4, 3)',
            ],
            'profile assignment set' => [
                'User', 'userProfileId', 3,
                'UPDATE User SET userProfileId = 3 WHERE id = 4',
            ],
        ];
    }

    #[Test]
    #[DataProvider('lockedReads')]
    public function aProtectedReadHoldsItsStateUntilCommit(string $table, string $column, int $id, string $write): void
    {
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $transaction = new IdentityWriteTransaction($this->db);

        $transaction->run(function () use ($table, $column, $id, $other, $write): void {
            $read = $this->queryFactory->newSelect()
                ->from($table)
                ->cols([$column])
                ->where($column . ' = :id', ['id' => $id]);
            $this->db->runQuery(QueryData::build($read));

            try {
                $other->exec($write);
                self::fail('Concurrent fixture write completed while the transaction held its read lock');
            } catch (PDOException $exception) {
                self::assertSame(1205, $exception->errorInfo[1] ?? null);
            }
        });

        self::assertSame(1, $other->exec($write));
    }

    #[Test]
    public function failureRollsBackTheIdentityWriteAndReleasesTheLock(): void
    {
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $before = $other->query('SELECT name FROM UserGroup WHERE id = 3')->fetchColumn();
        $transaction = new IdentityWriteTransaction($this->db);
        $failure = new RuntimeException('Synthetic transaction failure');

        try {
            $transaction->run(function () use ($failure): void {
                $update = $this->queryFactory->newUpdate()->table('UserGroup')
                    ->cols(['name' => 'Synthetic rollback check'])->where('id = :id', ['id' => 3]);
                $this->db->runQuery(QueryData::build($update));
                throw $failure;
            });
            self::fail('The identity transaction did not propagate the failure');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame($before, $other->query('SELECT name FROM UserGroup WHERE id = 3')->fetchColumn());
        self::assertSame(1, $other->exec("UPDATE UserGroup SET name = 'Synthetic release check' WHERE id = 3"));
    }
    #[Test]
    public function canStartAnotherWriteAfterTheConnectionLosesANestedTransaction(): void
    {
        $storage = getDbHandler();
        $connection = $storage->getConnection();
        $db = new \SP\Infrastructure\Database\Database($storage, $this->eventDispatcher);
        self::assertTrue($db->beginSerializableTransaction());
        self::assertTrue($db->beginTransaction());

        // Model the connection state after a server-side full rollback.
        self::assertTrue($connection->rollBack());
        $db->rollbackTransaction();
        $db->rollbackTransaction();

        self::assertTrue($db->beginSerializableTransaction());
        self::assertTrue($db->endTransaction());
    }

}
