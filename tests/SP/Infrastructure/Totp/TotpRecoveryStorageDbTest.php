<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Infrastructure\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Infrastructure\Database\PreparedSql;
use SP\Infrastructure\Totp\TotpEnrollmentStorage;
use SP\Infrastructure\Totp\TotpRecoveryStorage;
use SP\Tests\DatabaseRepositoryTestCase;

#[Group('integration')]
final class TotpRecoveryStorageDbTest extends DatabaseRepositoryTestCase
{
    private function storage(): TotpRecoveryStorage
    {
        $lock = self::createStub(MasterPasswordRequestLock::class);

        return new TotpRecoveryStorage(
            $this->dbHandler,
            $lock,
            self::createStub(HashService::class),
            new TotpEnrollmentStorage(
                $this->dbHandler,
                self::createStub(MasterKeyStore::class),
                $lock,
                self::createStub(CryptInterface::class)
            ),
            new PreparedSql($this->eventDispatcher)
        );
    }

    #[Test]
    public function sessionStateReadsPermissionsFromTheCurrentAssignment(): void
    {
        $this->executeSql("UPDATE UserProfile SET profile = '{\"accViewPass\":true}' WHERE id = 1");
        $this->executeSql("UPDATE UserProfile SET profile = '{\"accView\":true}' WHERE id = 2");
        $this->executeSql('UPDATE User SET userProfileId = 1, isDisabled = 0 WHERE id = 3');
        $storage = $this->storage();
        self::assertTrue($storage->enabledSessionState(3)->profile->isAccViewPass());

        $this->executeSql('UPDATE User SET userProfileId = 2 WHERE id = 3');
        $state = $storage->enabledSessionState(3);
        self::assertSame(2, $state->profileId);
        self::assertTrue($state->profile->isAccView());
        self::assertFalse($state->profile->isAccViewPass());
    }

    #[Test]
    public function invalidProfileCannotSupplyWebSessionPermissions(): void
    {
        $this->executeSql('UPDATE User SET userProfileId = 2, isDisabled = 0 WHERE id = 3');
        $this->executeSql("UPDATE UserProfile SET profile = '{\"accViewPass\":[]}' WHERE id = 2");

        $this->expectException(NoSuchItemException::class);
        $this->storage()->enabledSessionState(3);
    }
}
