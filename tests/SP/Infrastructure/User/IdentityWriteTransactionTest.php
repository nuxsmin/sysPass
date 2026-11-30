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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Infrastructure\User\IdentityWriteTransaction;

#[Group('unitary')]
final class IdentityWriteTransactionTest extends TestCase
{
    /** @return array<string, array{bool}> */
    public static function transactionFailures(): array
    {
        return ['start' => [true], 'commit' => [false]];
    }

    #[Test]
    #[DataProvider('transactionFailures')]
    public function driverFailureIsReportedAsADomainException(bool $failsAtStart): void
    {
        $database = $this->createMock(DatabaseInterface::class);
        $failure = new PDOException('Synthetic driver failure');
        if ($failsAtStart) {
            $database->method('beginSerializableTransaction')->willThrowException($failure);
            $database->expects(self::never())->method('endTransaction');
            $database->expects(self::never())->method('rollbackTransaction');
        } else {
            $database->method('beginSerializableTransaction')->willReturn(true);
            $database->method('endTransaction')->willThrowException($failure);
            $database->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        }

        try {
            (new IdentityWriteTransaction($database))->run(static function () use ($failsAtStart): void {
                self::assertFalse($failsAtStart, 'The operation must not run if starting the transaction failed');
            });
            self::fail('The transaction failure did not propagate');
        } catch (QueryException $exception) {
            self::assertSame('Identity write transaction failed', $exception->getMessage());
            self::assertSame($failure, $exception->getPrevious());
        }
    }
}
