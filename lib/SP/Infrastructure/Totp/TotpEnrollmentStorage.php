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

namespace SP\Infrastructure\Totp;

use PDO;
use PDOException;
use PDOStatement;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Exceptions\TotpEnrollmentStorageException;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\Totp\Ports\TotpEnrollmentRotation;
use Throwable;

final class TotpEnrollmentStorage implements TotpEnrollmentRepository, TotpEnrollmentRotation
{
    public function __construct(
        private readonly DbStorageHandler $storage,
        private readonly MasterKeyStore $masterKeyStore,
        private readonly MasterPasswordRequestLock $requestLock,
        private readonly CryptInterface $crypt
    ) {
    }

    public function find(int $userId): ?TotpEnrollment
    {
        $password = $this->masterKeyStore->get();
        $statement = $this->storage->getConnection()->prepare(
            'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ?'
        );
        $statement->execute([$userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decrypt($userId, $row['payload'], $row['protectedKey'], $password);
    }

    public function decode(
        int $userId,
        #[\SensitiveParameter] string $payload,
        #[\SensitiveParameter] string $protectedKey
    ): TotpEnrollment {
        return $this->decrypt($userId, $payload, $protectedKey, $this->masterKeyStore->get());
    }

    public function create(#[\SensitiveParameter] TotpEnrollment $enrollment): void
    {
        [$payload, $key] = $this->encode($enrollment);
        $connection = $this->storage->getConnection();
        $ownsTransaction = !$connection->inTransaction();
        if ($ownsTransaction) {
            $connection->beginTransaction();
        }

        try {
            $this->requestLock->protectWrite($connection);
            // Open the table under a transaction-duration metadata lock before checking its engine.
            $connection->query('SELECT 1 FROM TotpEnrollment LIMIT 0 FOR UPDATE')->closeCursor();
            $engine = $connection->query(
                "SELECT ENGINE FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'TotpEnrollment'"
            )->fetchColumn();
            if (!is_string($engine) || strcasecmp($engine, 'InnoDB') !== 0) {
                throw TotpEnrollmentStorageException::nonTransactionalStorage();
            }
            $statement = $connection->prepare(
                'INSERT INTO TotpEnrollment (userId, payload, protectedKey) VALUES (?, ?, ?)'
            );
            $this->writeRow($statement, [$enrollment->userId, $payload, $key], 'Unable to create TOTP enrollment');
            if ($ownsTransaction) {
                $connection->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{string, string} */
    public function encode(#[\SensitiveParameter] TotpEnrollment $enrollment): array
    {
        return $this->encrypt($enrollment, $this->masterKeyStore->get());
    }

    public function rotate(
        PDO $connection,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $newPassword
    ): void {
        if ($connection !== $this->storage->getConnection() || !$connection->inTransaction()) {
            throw TotpEnrollmentStorageException::transactionRequired();
        }

        $select = $connection->prepare(
            'SELECT userId, payload, protectedKey FROM TotpEnrollment WHERE userId > ? ORDER BY userId LIMIT 100 FOR UPDATE'
        );
        $update = $connection->prepare('UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = ?');
        $lastUserId = -1;
        do {
            $select->bindValue(1, $lastUserId, PDO::PARAM_INT);
            $select->execute();
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $lastUserId = (int)$row['userId'];
                $enrollment = $this->decrypt($lastUserId, $row['payload'], $row['protectedKey'], $currentPassword);
                [$payload, $key] = $this->encrypt($enrollment, $newPassword);
                $this->writeRow($update, [$payload, $key, $lastUserId], 'Unable to rotate TOTP enrollment');
            }
        } while ($rows !== []);
    }

    /** @param list<int|string> $parameters */
    private function writeRow(PDOStatement $statement, #[\SensitiveParameter] array $parameters, string $message): void
    {
        try {
            $written = $statement->execute($parameters) && $statement->rowCount() === 1;
        } catch (PDOException) {
            // Driver diagnostics can include bound column values.
            $written = false;
        }
        if (!$written) {
            throw TotpEnrollmentStorageException::writeFailed($message);
        }
    }

    /** @return array{string, string} */
    private function encrypt(
        #[\SensitiveParameter] TotpEnrollment $enrollment,
        #[\SensitiveParameter] string $password
    ): array {
        $this->assertValidSeed($enrollment->userId, $enrollment->seed);
        try {
            $key = $this->crypt->makeSecuredKey($password);
            if (!is_string($key)) {
                throw TotpEnrollmentStorageException::encryptionFailed();
            }
            $payload = $this->prefix($enrollment->userId) . (int)$enrollment->active . $enrollment->seed;

            return [$this->crypt->encrypt($payload, $key, $password), $key];
        } catch (CryptException) {
            throw TotpEnrollmentStorageException::encryptionFailed();
        }
    }

    private function decrypt(
        int $userId,
        #[\SensitiveParameter] string $ciphertext,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] string $password
    ): TotpEnrollment {
        try {
            $payload = $this->crypt->decrypt($ciphertext, $key, $password);
        } catch (CryptException) {
            throw TotpEnrollmentStorageException::decryptionFailed();
        }

        $prefix = $this->prefix($userId);
        $active = $payload[strlen($prefix)] ?? '';
        if (!str_starts_with($payload, $prefix) || ($active !== '0' && $active !== '1')) {
            throw TotpEnrollmentStorageException::invalidPayload();
        }
        $seed = substr($payload, strlen($prefix) + 1);
        $this->assertValidSeed($userId, $seed);

        return new TotpEnrollment($userId, $active === '1', $seed);
    }

    private function prefix(int $userId): string
    {
        return 'syspass-totp-v1:' . $userId . ':';
    }

    private function assertValidSeed(int $userId, #[\SensitiveParameter] string $seed): void
    {
        if ($userId < 1 || $userId > 65535 || strlen($seed) < 10 || strlen($seed) > 64) {
            throw TotpEnrollmentStorageException::invalidPayload();
        }
    }
}
