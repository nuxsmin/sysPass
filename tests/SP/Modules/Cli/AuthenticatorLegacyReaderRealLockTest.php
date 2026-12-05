<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass, distributed under the GNU GPL v3 or later.
 */

declare(strict_types=1);

namespace SP\Tests\Modules\Cli;

use DI\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Crypt\ValidatedMasterKeyStore;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Plugin\Exceptions\AuthenticatorLegacyReaderException;
use SP\Domain\Plugin\Ports\AuthenticatorLegacyReader;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserRepository;
use SP\Infrastructure\Crypt\MasterPasswordRequestLock as RealRequestLock;
use SP\Infrastructure\Database\PDOWrapper;
use SP\Tests\Infrastructure\Crypt\IsolatedMasterPasswordDatabase;
use SP\Tests\Stubs\AuthenticatorEncryptedLegacyFixture as Encrypted;

#[Group('integration')]
final class AuthenticatorLegacyReaderRealLockTest extends CliTestCase
{
    use IsolatedMasterPasswordDatabase;

    #[Test]
    public function readerUsesTheValidatedKeyOnlyWhileTheRealLockIsHeld(): void
    {
        $connection = $this->isolatedDatabase();
        $connection->exec('CREATE TABLE Config (parameter VARCHAR(50) PRIMARY KEY, value VARCHAR(255)) ENGINE=InnoDB');
        $insert = $connection->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?)');
        $insert->execute(['masterPwd', Hash::hashMasterKey(Encrypted::PASSWORD)]);
        $insert->execute(['masterPasswordActivityLock', '1']);

        $config = $this->createStub(ConfigDataInterface::class);
        $config->method('isInstalled')->willReturn(true);
        $wrapper = $this->createStub(PDOWrapper::class);
        $wrapper->method('build')->willReturn($connection);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(new QueryResult([new User(['id' => 42])]));
        $container = self::$dic;
        if (!$container instanceof Container) {
            self::fail('Expected the production DI container');
        }
        $container->set(ConfigDataInterface::class, $config);
        $container->set(PDOWrapper::class, $wrapper);
        $container->set(UserRepository::class, $users);

        $lock = $container->get(MasterPasswordRequestLock::class);
        $store = $container->get(MasterKeyStore::class);
        $reader = $container->get(AuthenticatorLegacyReader::class);
        self::assertInstanceOf(RealRequestLock::class, $lock);
        self::assertInstanceOf(ValidatedMasterKeyStore::class, $store);

        try {
            $this->assertKeyContextRejected($reader);
            $lock->acquire();
            $store->set(Encrypted::PASSWORD);
            $record = $reader->readRow('Authenticator', 42, Encrypted::DATA, Encrypted::KEY);
            self::assertSame(42, $record->userId);
            self::assertSame('JBSWY3DPEHPK3PXP', $record->secret);

            $lock->release();
            $this->assertKeyContextRejected($reader);
            $update = $connection->prepare('UPDATE Config SET value = ? WHERE parameter = ?');
            $update->execute([Hash::hashMasterKey('synthetic-rotated-password'), 'masterPwd']);
            $lock->acquire();
            $this->assertKeyContextRejected($reader);
        } finally {
            $store->clear();
            $lock->release();
        }
        self::assertFalse($lock->isActive());
        $this->assertKeyContextRejected($reader);
    }

    private function assertKeyContextRejected(AuthenticatorLegacyReader $reader): void
    {
        try {
            $reader->readRow('Authenticator', 42, Encrypted::DATA, Encrypted::KEY);
            self::fail('Expected a key context failure');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame(AuthenticatorLegacyReaderException::KEY_CONTEXT, $e->getCode());
            self::assertNull($e->getPrevious());
        }
    }
}
