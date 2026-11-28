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

namespace SP\Tests\Infrastructure\Totp;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Exceptions\TotpEnrollmentStorageException;
use SP\Infrastructure\Database\PreparedSql;
use SP\Infrastructure\Totp\TotpEnrollmentStorage;
use SP\Infrastructure\Totp\TotpRecoveryStorage;

#[Group('unitary')]
final class TotpEnrollmentStorageTest extends TestCase
{
    #[Test]
    public function malformedRecoveryCodesAreRejectedBeforeDatabaseOrHashWork(): void
    {
        $storage = $this->createMock(DbStorageHandler::class);
        $storage->expects(self::never())->method('getConnection');
        $hash = $this->createMock(HashService::class);
        $hash->expects(self::never())->method('checkHashKey');
        $lock = $this->createStub(MasterPasswordRequestLock::class);
        $enrollments = new TotpEnrollmentStorage($storage, $this->createStub(MasterKeyStore::class), $lock, new Crypt());
        $preparedSql = new PreparedSql($this->createStub(EventDispatcherInterface::class));
        $recovery = new TotpRecoveryStorage($storage, $lock, $hash, $enrollments, $preparedSql);
        $version = new TotpRecoveryVersion(42, 'g' . str_repeat('a', 22), 'g' . str_repeat('b', 22));

        foreach (['', 'v1-00-' . str_repeat('a', 32), 'v1-11-' . str_repeat('a', 32),
            'v1-01-' . str_repeat('A', 32), 'v1-01-' . str_repeat('a', 33), str_repeat('a', 4096)] as $code) {
            self::assertFalse($recovery->consume($version, $code));
        }
    }

    #[Test]
    public function confirmedEnrollmentReadRejectsMalformedCiphertext(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE TotpEnrollment (userId INTEGER PRIMARY KEY, payload BLOB, protectedKey BLOB)');
        $handler = $this->createStub(DbStorageHandler::class);
        $handler->method('getConnection')->willReturn($pdo);
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn('synthetic master password');
        $crypt = new Crypt();
        $storage = new TotpEnrollmentStorage($handler, $keys, $this->createStub(MasterPasswordRequestLock::class), $crypt);
        self::assertNull($storage->find(42));

        $key = $crypt->makeSecuredKey('synthetic master password');
        self::assertIsString($key);
        $ciphertext = $crypt->encrypt('syspass-totp-v1:42:0synthetic seed bytes', $key, 'synthetic master password');
        $pdo->prepare('INSERT INTO TotpEnrollment VALUES (?, ?, ?)')->execute([42, $ciphertext, $key]);
        self::assertEquals(new TotpEnrollment(42, false, 'synthetic seed bytes'), $storage->find(42));

        $pdo->exec("UPDATE TotpEnrollment SET payload = 'malformed'");
        $this->expectException(TotpEnrollmentStorageException::class);
        $this->expectExceptionCode(TotpEnrollmentStorageException::DECRYPTION_FAILED);
        $storage->find(42);
    }
}
