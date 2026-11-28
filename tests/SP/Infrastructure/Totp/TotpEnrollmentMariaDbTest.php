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

use Aura\SqlQuery\QueryFactory;
use Aura\SqlQuery\QueryInterface;
use PDO;
use PDOException;
use PDOStatement;
use PharData;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use SP\Core\Context\StatelessMasterKeyStore;
use SP\Core\Crypt\ValidatedMasterKeyStore;
use SP\Core\PhpExtensionChecker;
use SP\Domain\Account\Ports\AccountMasterPasswordService;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Config\Services\Config;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Crypt\Adapters\HashServiceAdapter;
use SP\Domain\Crypt\Dtos\UpdateMasterPassRequest;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock as RequestLockPort;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Crypt\Services\MasterPass;
use SP\Domain\CustomField\Ports\CustomFieldCryptService;
use SP\Domain\Database\Enums\DbStorageDriver;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Database\Ports\QueryFactoryInterface;
use SP\Domain\Export\Dtos\BackupFile as BackupFileDto;
use SP\Domain\Export\Dtos\BackupFiles;
use SP\Domain\Export\Dtos\BackupType;
use SP\Domain\Export\Services\BackupFile;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\Log\Ports\FileHandlerProvider;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Upgrade\Services\Upgrade;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Infrastructure\Common\Repositories\SimpleRepository;
use SP\Infrastructure\Config\Repositories\Config as ConfigRepository;
use SP\Infrastructure\Crypt\MasterPasswordRequestLock;
use SP\Infrastructure\Crypt\MasterPasswordStorageGuard;
use SP\Infrastructure\Database\Database;
use SP\Infrastructure\Database\DatabaseFileFactory;
use SP\Infrastructure\Database\DatabaseUtil;
use SP\Infrastructure\Database\MysqlFileParser;
use SP\Infrastructure\Database\PDOWrapper;
use SP\Infrastructure\Database\QueryFactoryAdapter;
use SP\Infrastructure\File\ArchiveHandlerFactory;
use SP\Infrastructure\File\FileHandlerFactory;
use SP\Infrastructure\Totp\TotpEnrollmentSchema;
use SP\Infrastructure\Totp\TotpEnrollmentStorage;
use SP\Infrastructure\Totp\TotpRecoveryStorage;
use SP\Modules\Cli\Commands\Totp\RevokeRestoredCodesCommand;
use SP\Tests\Infrastructure\Crypt\IsolatedMasterPasswordDatabase;
use SP\Tests\Stubs\InMemoryFileHandler;
use SP\Tests\UnitaryTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('integration')]
final class TotpEnrollmentMariaDbTest extends UnitaryTestCase
{
    use IsolatedMasterPasswordDatabase;

    private const OLD = 'synthetic old master password';
    private const NEW = 'synthetic new master password';

    #[Test]
    public function webAttemptsAreSharedAndResetConfirmationConsumesTheMarker(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        // Model the durable state that the later administrator reset will create.
        $this->installWebSchema($pdo);
        $marker = random_bytes(16);
        $pdo->prepare('INSERT INTO TotpWebState (userId, resetMarker) VALUES (1, ?)')->execute([$marker]);
        $otherSession = new TotpRecoveryStorage($this->storage($pdo), $lock, new HashServiceAdapter(), $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                self::assertTrue(($attempt % 2 ? $recovery : $otherSession)->reserveAttempt(1));
            }
            self::assertFalse($otherSession->reserveAttempt(1));
            self::assertTrue($otherSession->reserveAttempt(2));
            self::assertSame($marker, $recovery->resetMarker(1));
            $enrollment = new TotpEnrollment(1, true, 'synthetic confirmed seed');
            $step = intdiv(time(), 30);
            self::assertNull($recovery->confirmReset($enrollment, random_bytes(16), time(), time(), $step));
            self::assertNull($recovery->confirmReset($enrollment, $marker, time(), time() - 300, $step));
            self::assertNull($enrollments->find(1));
            self::assertSame($marker, $recovery->resetMarker(1));
            $pdo->exec("CREATE TRIGGER fail_reset_codes BEFORE INSERT ON TotpRecoveryVerifier
                       FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'");
            $this->assertRejected(
                static fn() => $recovery->confirmReset($enrollment, $marker, time(), time(), intdiv(time(), 30)),
                'Unable to update TOTP recovery storage'
            );
            self::assertSame($marker, $recovery->resetMarker(1));
            self::assertNull($enrollments->find(1));
            $pdo->exec('DROP TRIGGER fail_reset_codes');
            $confirmedStep = intdiv(time(), 30);
            $codes = $recovery->confirmReset($enrollment, $marker, time(), time(), $confirmedStep);
            self::assertCount(10, $codes);
            self::assertNull($recovery->resetMarker(1));
            self::assertNull($recovery->confirmReset($enrollment, $marker, time(), time(), $confirmedStep));
            self::assertTrue($recovery->consume($recovery->currentVersion(1), $codes[0]));
            $version = $recovery->currentVersion(1);
            self::assertFalse($recovery->consumeTotpStep($version, $confirmedStep));
            $step = max($confirmedStep + 1, intdiv(time(), 30));
            self::assertTrue($recovery->consumeTotpStep($version, $step));
            self::assertFalse($otherSession->consumeTotpStep($version, $step));
            self::assertFalse($recovery->consumeTotpStep($version, $step - 1));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function confirmedReplacementIssuesCodesAndRetiresItsGrant(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $this->installWebSchema($pdo);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic old seed'));
            $version = $recovery->currentVersion(1);
            $oldCodes = $recovery->regenerate(...self::mutation($version));
            $grant = self::mutation($recovery->currentVersion(1));
            $replacement = new TotpEnrollment(1, true, 'synthetic new seed');
            self::assertTrue($recovery->reserveAttempt(1));
            $step = intdiv(time(), 30);
            $codes = $recovery->replaceAndIssue(...[...$grant, $replacement, $step]);
            self::assertCount(10, $codes);
            self::assertEquals($replacement, $enrollments->find(1));
            self::assertNull($recovery->replaceAndIssue(...[...$grant, $replacement, $step]));
            $current = $recovery->currentVersion(1);
            self::assertFalse($recovery->consume($current, $oldCodes[0]));
            self::assertTrue($recovery->consume($current, $codes[0]));
            self::assertFalse($recovery->consume($current, $codes[0]));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function restoreCommandRequiresTheRestoredMasterPasswordAndAvailableStorage(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $config = new ConfigData();
        $config->setInstalled(true);
        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $tester = new CommandTester(new RevokeRestoredCodesCommand($keys, $recovery, new NullLogger(), $configFile));
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed'));
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            self::assertNotNull($recovery->regenerate(...self::mutation($version)));
            $keys->clear();

            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute([]));
            $tester->setInputs(['wrong synthetic password']);
            self::assertSame(1, $tester->execute(['--offline' => true]));
            self::assertStringNotContainsString('wrong synthetic password', $tester->getDisplay());
            self::assertFalse($recovery->restoredCodesAreRevoked());
            self::assertSame(10, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());

            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute(['--offline' => true, '--verify-only' => true]));
            $tester->setInputs([self::OLD]);
            self::assertSame(0, $tester->execute(['--offline' => true]));
            $tester->setInputs([self::OLD]);
            self::assertSame(0, $tester->execute(['--offline' => true, '--verify-only' => true]));
            $this->assertRejected($keys->get(...), 'Error while retrieving master password from context');

            $pdo->exec('DROP TABLE TotpRecoveryVerifier');
            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute(['--offline' => true]));
            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute(['--offline' => true, '--verify-only' => true]));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    #[TestWith([300, 0])]
    #[TestWith([0, 300])]
    public function testBothMutationsDenyExpiredProof(int $primaryAge, int $factorAge): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            $now = time();
            $proof = new TotpMutationProof(
                $version, 'session-a', TotpMutationPurpose::Recovery, $now - $primaryAge, $now - $factorAge
            );

            self::assertNull($recovery->regenerate(1, 'session-a', $proof));
            self::assertFalse($recovery->replace(1, 'session-a', $proof, new TotpEnrollment(1, true, 'replacement seed')));
            self::assertEquals($version, $recovery->currentVersion(1));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function proofExpiresWhileWaitingForReplacementLocks(bool $primaryExpires, bool $webStateLock): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $original = new TotpEnrollment(1, true, 'synthetic seed bytes');
            $enrollments->create($original);
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            if ($webStateLock) {
                $this->installWebSchema($pdo);
                self::assertTrue($recovery->reserveAttempt(1));
            }

            $this->withReplacementWorker($pdo, function ($input, int $threadId) use (
                $pdo, $version, $primaryExpires, $webStateLock
            ): void {
                $pdo->beginTransaction();
                $lockQuery = $webStateLock
                    ? 'SELECT resetMarker FROM TotpWebState WHERE userId = 1 FOR UPDATE'
                    : 'SELECT slot FROM TotpRecoveryVerifier WHERE userId = 1 AND slot = 1 FOR UPDATE';
                $pdo->query($lockQuery)->closeCursor();
                $now = time();
                $expiresAt = $now + ($webStateLock ? 14 : 5);
                $this->startReplacement(
                    $input,
                    $version,
                    $primaryExpires ? $expiresAt - 300 : $now,
                    $primaryExpires ? $now : $expiresAt - 300,
                    $webStateLock ? intdiv($now, 30) : null
                );
                $pattern = $webStateLock
                    ? 'SELECT resetMarker FROM TotpWebState%FOR UPDATE'
                    : 'SELECT slot FROM TotpRecoveryVerifier%FOR UPDATE';
                $this->awaitLockingRead($pdo, $threadId, $pattern, $webStateLock ? 10 : 4);
                self::assertLessThan($expiresAt, time(), 'Proof must still be fresh when the lock wait begins');
                time_sleep_until($expiresAt + 0.05);
                $pdo->commit();
            });

            self::assertEquals($original, $enrollments->find(1));
            self::assertEquals($version, $recovery->currentVersion(1));
            self::assertTrue($recovery->consume($version, $codes[0]));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function mutationRequiresTheCurrentUserSessionPurposeAndBothGenerations(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $original = new TotpEnrollment(1, true, 'synthetic seed bytes');
            $replacement = new TotpEnrollment(1, true, 'replacement seed');
            $enrollments->create($original);
            $enrollments->create(new TotpEnrollment(2, true, 'another synthetic seed'));
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            [, , $grant] = self::mutation($version);
            self::assertNull($recovery->regenerate(2, 'session-a', $grant));
            self::assertNull($recovery->regenerate(1, 'session-b', $grant));
            self::assertFalse($recovery->replace(1, 'session-b', $grant, $replacement));
            self::assertFalse($recovery->replace(2, 'session-a', $grant, new TotpEnrollment(2, true, 'replacement seed')));
            self::assertFalse($recovery->replace(1, 'session-a', $grant, new TotpEnrollment(2, true, 'replacement seed')));
            self::assertFalse($recovery->replace(1, 'session-a', $grant, new TotpEnrollment(1, false, 'synthetic seed bytes')));
            $now = time();
            $replaceOnly = new TotpMutationProof($version, 'session-a', TotpMutationPurpose::Replace, $now, $now);
            $regenerateOnly = new TotpMutationProof($version, 'session-a', TotpMutationPurpose::Regenerate, $now, $now);
            self::assertNull($recovery->regenerate(1, 'session-a', $replaceOnly));
            self::assertFalse($recovery->replace(1, 'session-a', $regenerateOnly, $replacement));
            $staleEnrollment = new TotpRecoveryVersion(
                1,
                TotpRecoveryVersion::initial(1)->enrollmentGeneration,
                $version->setGeneration
            );
            foreach ([$staleEnrollment, $version->nextSet()] as $stale) {
                [, , $proof] = self::mutation($stale);
                self::assertNull($recovery->regenerate(1, 'session-a', $proof));
                self::assertFalse($recovery->replace(1, 'session-a', $proof, $replacement));
            }
            self::assertEquals($version, $recovery->currentVersion(1));
            self::assertEquals($original, $enrollments->find(1));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function waitingMutationRejectsTheSameGrantAfterTheWinnerCommits(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $original = new TotpEnrollment(1, true, 'synthetic seed bytes');
            $enrollments->create($original);
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $oldCodes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($oldCodes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            self::assertTrue($recovery->consume($version, $oldCodes[0]));
            $now = time();
            $proof = new TotpMutationProof($version, 'session-a', TotpMutationPurpose::Recovery, $now, $now);
            $this->withReplacementWorker(
                $pdo,
                function ($input, int $threadId) use ($pdo, $lock, $enrollments, $proof, $version, $now): void {
                    $fence = $this->createStub(RequestLockPort::class);
                    $fence->method('isActive')->willReturnCallback($lock->isActive(...));
                    $fence->method('protectWrite')->willReturnCallback(
                        function (PDO $connection) use ($lock, $input, $threadId, $version, $now): void {
                            $lock->protectWrite($connection);
                            // Pause the winner inside its write transaction, with the User locked.
                            $connection->query('SELECT id FROM User WHERE id = 1 FOR UPDATE')->closeCursor();
                            $this->startReplacement($input, $version, $now, $now);
                            $this->awaitLockingRead($connection, $threadId, 'SELECT isDisabled FROM `User`%FOR UPDATE');
                        }
                    );
                    $winner = new TotpRecoveryStorage($this->storage($pdo), $fence, new HashServiceAdapter(), $enrollments);
                    self::assertNotNull($winner->regenerate(1, 'session-a', $proof));
                }
            );
            self::assertNull($recovery->regenerate(1, 'session-a', $proof));
            self::assertEquals($original, $enrollments->find(1));
            $updated = $recovery->currentVersion(1);
            self::assertNotNull($updated);
            self::assertSame($version->enrollmentGeneration, $updated->enrollmentGeneration);
            self::assertNotSame($version->setGeneration, $updated->setGeneration);
            self::assertFalse($recovery->consume($updated, $oldCodes[1]));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function recoveryCodesAreScopedSingleUseAndReplacedAsASet(): void
    {
        [$pdo, $lock, $keys, $enrollments, $rotation, $request] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            self::assertNull($recovery->currentVersion(3));
            $enrollments->create(new TotpEnrollment(1, true, 'active synthetic seed'));
            $enrollments->create(new TotpEnrollment(2, false, 'inactive synthetic seed'));
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            self::assertCount(10, $codes);
            self::assertCount(10, array_unique($codes));
            self::assertMatchesRegularExpression('/\Av1-01-[0-9a-f]{32}\z/', $codes[0]);
            $version = $recovery->currentVersion(1);
            $otherVersion = $recovery->currentVersion(2);
            self::assertNotNull($version);
            self::assertNotNull($otherVersion);
            self::assertSame($initial->enrollmentGeneration, $version->enrollmentGeneration);
            self::assertNotSame($initial->setGeneration, $version->setGeneration);
            $wrongCode = substr($codes[0], 0, -1) . (str_ends_with($codes[0], '0') ? '1' : '0');
            self::assertFalse($recovery->consume($version, $wrongCode));
            self::assertFalse($recovery->consume($otherVersion, $codes[0]));
            self::assertFalse($recovery->consume($initial, $codes[0]));
            self::assertTrue($recovery->consume($version, $codes[0]));
            self::assertFalse($recovery->consume($version, $codes[0]));
            self::assertNull($recovery->regenerate(...self::mutation($initial)));
            self::assertNotNull($recovery->regenerate(...self::mutation($version)));
            $updated = $recovery->currentVersion(1);
            self::assertNotNull($updated);
            self::assertFalse($recovery->consume($updated, $codes[1]));
            $inactiveCodes = $recovery->regenerate(...self::mutation($otherVersion));
            self::assertNotNull($inactiveCodes);
            $inactiveVersion = $recovery->currentVersion(2);
            self::assertNotNull($inactiveVersion);
            self::assertTrue($recovery->consume($inactiveVersion, $inactiveCodes[0]));
        } finally {
            $keys->clear();
            $lock->release();
        }

        $rotation->changeMasterPassword($request);
        $lock->acquire();
        try {
            self::assertEquals($inactiveVersion, $recovery->currentVersion(2));
            self::assertFalse($recovery->consume($inactiveVersion, $inactiveCodes[0]));
            self::assertTrue($recovery->consume($inactiveVersion, $inactiveCodes[1]));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function recoveryRollbackPreservesTheOldSetAndDoesNotSpendTheCode(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            $pdo->exec("CREATE TRIGGER reject_verifier_insert BEFORE INSERT ON TotpRecoveryVerifier FOR EACH ROW
                BEGIN IF NEW.slot = 5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic write failure'; END IF; END");
            $grant = self::mutation($version);
            $this->assertRejected(static fn() => $recovery->regenerate(...$grant), 'Unable to update TOTP recovery storage');
            self::assertFalse($pdo->inTransaction());
            self::assertEquals($version, $recovery->currentVersion(1));
            $pdo->exec('DROP TRIGGER reject_verifier_insert');

            $pdo->exec("CREATE TRIGGER reject_verifier_delete BEFORE DELETE ON TotpRecoveryVerifier FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic delete failure'");
            $this->assertRejected(static fn() => $recovery->consume($version, $codes[0]), 'Unable to update TOTP recovery storage');
            self::assertFalse($pdo->inTransaction());
            $pdo->exec('DROP TRIGGER reject_verifier_delete');
            self::assertTrue($recovery->consume($version, $codes[0]));
            self::assertTrue($recovery->consume($version, $codes[9]));
            self::assertNotNull($recovery->regenerate(...$grant));
            self::assertNull($recovery->regenerate(...$grant));
            [$userId, $session, $proof] = $grant;
            self::assertFalse($recovery->replace($userId, $session, $proof, new TotpEnrollment(1, true, 'replacement seed')));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function replacementRollbackPreservesTheEnrollmentCodesAndGrant(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $original = new TotpEnrollment(1, true, 'synthetic seed bytes');
            $replacement = new TotpEnrollment(1, true, 'replacement seed');
            $enrollments->create($original);
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            [$userId, $session, $proof] = self::mutation($version);
            $pdo->exec("CREATE TRIGGER reject_generation_update BEFORE UPDATE ON TotpRecoverySet FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic write failure'");
            $this->assertRejected(
                static fn() => $recovery->replace($userId, $session, $proof, $replacement),
                'Unable to update TOTP recovery storage'
            );
            $pdo->exec('DROP TRIGGER reject_generation_update');
            self::assertEquals($original, $enrollments->find(1));
            self::assertEquals($version, $recovery->currentVersion(1));
            self::assertTrue($recovery->consume($version, $codes[0]));
            self::assertTrue($recovery->replace($userId, $session, $proof, $replacement));
            self::assertNull($recovery->regenerate($userId, $session, $proof));
            $updated = $recovery->currentVersion(1);
            self::assertNotNull($updated);
            self::assertNotSame($version->enrollmentGeneration, $updated->enrollmentGeneration);
            self::assertFalse($recovery->consume($updated, $codes[1]));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function recoveryWritesRequireTheRequestFenceAndSerializeOnTheUser(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $this->assertRejected(static fn() => $recovery->currentVersion(1), 'requires a request lock');
        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
        $writer->exec('SET innodb_lock_wait_timeout = 1');
        $competing = new TotpRecoveryStorage($this->storage($writer), $lock, new HashServiceAdapter(), $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);

            $pdo->beginTransaction();
            $pdo->exec('UPDATE User SET isDisabled = 1 WHERE id = 1');
            $this->assertRejected(static fn() => $recovery->regenerate(...self::mutation($version)), 'requires a request lock');
            self::assertTrue($pdo->inTransaction());
            $this->assertRejected(static fn() => $competing->consume($version, $codes[0]), 'Unable to update TOTP recovery storage');
            self::assertFalse($writer->inTransaction());
            $pdo->commit();

            self::assertNull($competing->currentVersion(1));
            self::assertFalse($competing->consume($version, $codes[0]));
            self::assertNull($competing->regenerate(...self::mutation($version)));
            $pdo->exec('UPDATE User SET isDisabled = 0 WHERE id = 1');
            $hash = $this->createStub(HashService::class);
            $hash->method('checkHashKey')->willReturnCallback(
                static function (string $value, string $verifier) use ($competing, $version, $codes): bool {
                    self::assertTrue((new HashServiceAdapter())->checkHashKey($value, $verifier));
                    self::assertTrue($competing->consume($version, $codes[0]));

                    return true;
                }
            );
            $overlapping = new TotpRecoveryStorage($this->storage($pdo), $lock, $hash, $enrollments);
            self::assertFalse($overlapping->consume($version, $codes[0]));
            $pdo->exec('DELETE FROM User WHERE id = 1');
            self::assertNull($competing->currentVersion(1));
            self::assertFalse($competing->consume($version, $codes[1]));
            $pdo->exec('INSERT INTO User (id) VALUES (1)');
            $enrollments->create(new TotpEnrollment(1, true, 'replacement synthetic seed'));
            $newVersion = $recovery->currentVersion(1);
            self::assertNotNull($newVersion);
            self::assertNotSame($version->enrollmentGeneration, $newVersion->enrollmentGeneration);
            self::assertNull($competing->regenerate(...self::mutation($version)));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function aConsumeVerifiedBeforeRegenerationCannotSpendAReplacementCode(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
        $competing = new TotpRecoveryStorage($this->storage($writer), $lock, new HashServiceAdapter(), $enrollments);

        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $codes = $recovery->regenerate(...self::mutation($initial));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);

            $replacement = null;
            $hash = $this->createMock(HashService::class);
            $hash->expects(self::once())->method('checkHashKey')->willReturnCallback(
                static function (string $value, string $verifier) use ($competing, $version, &$replacement): bool {
                    self::assertTrue((new HashServiceAdapter())->checkHashKey($value, $verifier));
                    $replacement = $competing->regenerate(...self::mutation($version));

                    return true;
                }
            );
            $consumer = new TotpRecoveryStorage($this->storage($pdo), $lock, $hash, $enrollments);
            self::assertFalse($consumer->consume($version, $codes[0]));

            $updated = $recovery->currentVersion(1);
            self::assertNotNull($updated);
            self::assertNotEquals($version, $updated);
            self::assertNotNull($replacement);
            self::assertFalse($recovery->consume($updated, $codes[0]));
            self::assertTrue($recovery->consume($updated, $replacement[0]));
            self::assertFalse($recovery->consume($updated, $replacement[0]));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function regenerationRejectsNontransactionalVerifierStorageBeforeWriting(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $initial = $recovery->currentVersion(1);
            self::assertNotNull($initial);
            $pdo->exec('ALTER TABLE TotpRecoveryVerifier DROP FOREIGN KEY fk_TotpRecoveryVerifier_userId');
            $pdo->exec('ALTER TABLE TotpRecoveryVerifier ENGINE=MyISAM');

            $this->assertRejected(static fn() => $recovery->regenerate(...self::mutation($initial)), 'requires InnoDB');
            self::assertFalse($pdo->inTransaction());
            self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function rotationPreservesActiveAndInactiveEnrollmentsAndRejectsAStaleKey(): void
    {
        [$pdo, $lock, $keys, $enrollments, $rotation, $request] = $this->fixture();
        $active = new TotpEnrollment(1, true, str_repeat("\x00\xff", 5));
        $inactive = new TotpEnrollment(2, false, 'inactive synthetic seed');
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create($active);
            $enrollments->create($inactive);
            self::assertEquals($active, $enrollments->find(1));
            self::assertEquals($inactive, $enrollments->find(2));
            try {
                $rotation->changeMasterPassword($request);
                self::fail('An outstanding shared request lock must block rotation');
            } catch (ServiceException $e) {
                self::assertStringContainsString('activity is busy', $e->getMessage());
            }
        } finally {
            $lock->release();
        }

        $before = $this->rows($pdo);
        $rotation->changeMasterPassword($request);
        $after = $this->rows($pdo);
        self::assertCount(2, $after);
        foreach ($after as $index => $row) {
            self::assertNotSame($before[$index]['payload'], $row['payload']);
            self::assertNotSame($before[$index]['protectedKey'], $row['protectedKey']);
            try {
                (new Crypt())->decrypt($row['payload'], $row['protectedKey'], self::OLD);
                self::fail('The old password must fail to decrypt rotated ciphertext');
            } catch (CryptException) {
                // The committed ciphertext can only be read using the new password.
            }
        }

        $lock->acquire();
        try {
            $this->assertRejected(static fn() => $enrollments->find(1), 'master password has changed');
            $this->assertRejected(static fn() => $enrollments->create(new TotpEnrollment(3, true, 'synthetic seed')), 'master password has changed');
            self::assertFalse($pdo->inTransaction());
            $keys->clear();
            $keys->set(self::NEW);
            $this->assertRejected(static fn() => $enrollments->create($active), 'Unable to create TOTP enrollment');
            $this->assertRejected(static fn() => $enrollments->create(new TotpEnrollment(99, true, 'synthetic seed')), 'Unable to create TOTP enrollment');
            self::assertEquals($active, $enrollments->find(1));
            self::assertEquals($inactive, $enrollments->find(2));
            self::assertNull($enrollments->find(3));
            $pdo->exec('UPDATE User SET isDisabled = 1 WHERE id = 2');
            self::assertEquals($inactive, $enrollments->find(2));
            $pdo->exec('DELETE FROM User WHERE id = 2');
            self::assertNull($enrollments->find(2));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function createRejectsNonTransactionalStorageInsideAnOuterTransaction(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $pdo->exec('ALTER TABLE TotpEnrollment DROP FOREIGN KEY fk_TotpEnrollment_userId');
        $pdo->exec('ALTER TABLE TotpEnrollment ENGINE=MyISAM');
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $pdo->beginTransaction();
            try {
                $this->assertRejected(
                    static fn() => $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes')),
                    'requires InnoDB'
                );
                self::assertTrue($pdo->inTransaction());
            } finally {
                $pdo->rollBack();
                self::assertSame([], $this->rows($pdo));
            }
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function schemaCannotChangeBetweenEnrollmentMetadataCheckAndInsert(): void
    {
        [$pdo, $lock, $keys] = $this->fixture();
        $pdo->exec('SET lock_wait_timeout = 1');
        $schema = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $dsn = 'mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $schema;
        $writer = new class($dsn, 'root', getenv('DB_PASS') ?: '') extends PDO {
            public ?\Closure $beforeEngineCheck = null;

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                if (str_contains($query, 'information_schema.TABLES') && $this->beforeEngineCheck !== null) {
                    ($this->beforeEngineCheck)();
                }

                return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
            }
        };
        $writer->beforeEngineCheck = static function () use ($pdo): void {
            try {
                $pdo->exec('ALTER TABLE TotpEnrollment DROP FOREIGN KEY fk_TotpEnrollment_userId');
                self::fail('DDL must wait for enrollment creation to finish');
            } catch (PDOException $e) {
                self::assertSame(1205, $e->errorInfo[1]);
            }
        };

        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments = new TotpEnrollmentStorage($this->storage($writer), $keys, $lock, new Crypt());
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM TotpEnrollment')->fetchColumn());
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function anEnrollmentWriteRetainsItsFenceAfterTheRequestLockIsReleased(): void
    {
        [$pdo, $lock, $keys, $enrollments, , $request, $other] = $this->fixture();
        $enrollment = new TotpEnrollment(1, true, 'synthetic seed bytes');
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $pdo->beginTransaction();
            $enrollments->create($enrollment);
        } finally {
            $keys->clear();
            $lock->release();
        }

        $other->exec('SET innodb_lock_wait_timeout = 1');
        $guard = new MasterPasswordStorageGuard($this->storage($other));
        $other->beginTransaction();
        try {
            $this->assertRejected(
                static fn() => $guard->lockAndVerifyCurrentPassword($request->getCurrentMasterPass()),
                'activity is busy'
            );
            self::assertSame(0, (int)$other->query('SELECT COUNT(*) FROM TotpEnrollment')->fetchColumn());
        } finally {
            $other->rollBack();
            $pdo->commit();
        }

        $other->beginTransaction();
        try {
            $guard->lockAndVerifyCurrentPassword($request->getCurrentMasterPass());
            self::assertSame(1, (int)$other->query('SELECT COUNT(*) FROM TotpEnrollment')->fetchColumn());
        } finally {
            $other->rollBack();
        }
    }

    #[Test]
    public function createRejectsLossOfRequestLockAfterKeyValidation(): void
    {
        [$pdo, $lock, $keys] = $this->fixture();
        $crypt = new Crypt();
        $interrupt = $this->createStub(CryptInterface::class);
        $interrupt->method('makeSecuredKey')->willReturnCallback($crypt->makeSecuredKey(...));
        $interrupt->method('encrypt')->willReturnCallback(static function (
            string $payload, string $key, string $password
        ) use ($crypt, $lock): string {
            $encrypted = $crypt->encrypt($payload, $key, $password);
            $lock->release();

            return $encrypted;
        });
        $enrollments = new TotpEnrollmentStorage($this->storage($pdo), $keys, $lock, $interrupt);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $this->assertRejected(
                static fn() => $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes')),
                'request lock is not held'
            );
            self::assertFalse($pdo->inTransaction());
            self::assertSame([], $this->rows($pdo));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function rotationIncludesEnrollmentsBeyondTheFirstBatch(): void
    {
        [$pdo, $lock, $keys, $enrollments, $rotation, $request] = $this->fixture();
        $crypt = new Crypt();
        $key = $crypt->makeSecuredKey(self::OLD);
        self::assertIsString($key);
        $user = $pdo->prepare('INSERT INTO User (id) VALUES (?)');
        $row = $pdo->prepare('INSERT INTO TotpEnrollment VALUES (?, ?, ?)');
        $seed = 'synthetic seed bytes';
        for ($id = 1; $id <= 101; ++$id) {
            if ($id > 3) {
                $user->execute([$id]);
            }
            $row->execute([$id, $crypt->encrypt("syspass-totp-v1:$id:0$seed", $key, self::OLD), $key]);
        }

        $rotation->changeMasterPassword($request);

        $lock->acquire();
        try {
            $keys->set(self::NEW);
            self::assertCount(101, $this->rows($pdo));
            foreach ([1, 100, 101] as $id) {
                self::assertEquals(new TotpEnrollment($id, false, $seed), $enrollments->find($id));
            }
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function schemaUpgradeRejectsWrongShapeAndRetriesWithoutReplayingCompletedDdl(): void
    {
        $pdo = $this->isolatedDatabase();
        $pdo->exec('CREATE TABLE User (id SMALLINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE CustomFieldDefinition (id INT PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE CustomFieldData (id INT PRIMARY KEY, moduleId INT NOT NULL, itemId INT NOT NULL,
            definitionId INT NOT NULL, CONSTRAINT fk_CustomFieldData_definitionId FOREIGN KEY (definitionId)
            REFERENCES CustomFieldDefinition (id)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE AuthToken (id INT PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE TotpEnrollment (userId SMALLINT UNSIGNED PRIMARY KEY,
            payload VARBINARY(512) NOT NULL, protectedKey VARBINARY(512) NOT NULL) ENGINE=InnoDB');

        $storage = $this->storage($pdo);
        $events = $this->createStub(EventDispatcherInterface::class);
        $database = new Database($storage, $events);
        $schema = new TotpEnrollmentSchema($database, new QueryFactoryAdapter());
        $schemaUpgrade = new UpgradeDatabase($this->config, $events, $this->context,
            $database, dirname(__DIR__, 4) . '/schemas', new DatabaseFileFactory(), $schema);
        $appLock = $this->createStub(AppLockHandler::class);
        $appLock->method('tryLock')->willReturn(true);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($schemaUpgrade);
        $upgrade = new Upgrade($this->config, $events, $this->context,
            $this->createStub(FileHandlerProvider::class), $container, $appLock);
        $upgrade->registerUpgradeHandler(UpgradeDatabase::class);
        $config = (new ConfigData())->setAppVersion('320.0')->setConfigVersion('320.0')->setDatabaseVersion('320.0');

        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP enrollment table');
        self::assertSame('400.24210101', $config->getDatabaseVersion());
        self::assertSame('320.0', $config->getAppVersion());
        self::assertFalse($pdo->query("SHOW COLUMNS FROM CustomFieldData LIKE 'id'")->fetchColumn());

        $pdo->exec('DROP TABLE TotpEnrollment');
        $pdo->exec('CREATE TABLE TotpRecoveryVerifier (userId SMALLINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP recovery verifier table');
        self::assertSame(UpgradeDatabase::TOTP_SCHEMA_VERSION, $config->getDatabaseVersion());
        self::assertSame('320.0', $config->getAppVersion());
        $pdo->exec('DROP TABLE TotpRecoveryVerifier');
        $this->installRecoverySchema($pdo);
        $pdo->exec('ALTER TABLE TotpRecoveryVerifier ADD UNIQUE INDEX unique_slot (slot)');
        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP recovery verifier table');
        self::assertSame(UpgradeDatabase::TOTP_SCHEMA_VERSION, $config->getDatabaseVersion());
        self::assertSame('320.0', $config->getAppVersion());
        $pdo->exec('ALTER TABLE TotpRecoveryVerifier DROP INDEX unique_slot, ADD UNIQUE INDEX redundant_slot_user (slot, userId)');
        $pdo->exec('ALTER TABLE TotpRecoveryVerifier ADD CONSTRAINT unexpected_slot_check CHECK (slot < 10)');
        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP recovery verifier table');
        self::assertSame(UpgradeDatabase::TOTP_SCHEMA_VERSION, $config->getDatabaseVersion());
        self::assertSame('320.0', $config->getAppVersion());
        $pdo->exec('ALTER TABLE TotpRecoveryVerifier DROP CONSTRAINT unexpected_slot_check');
        $upgrade->upgrade('320.0', $config);
        self::assertSame(UpgradeDatabase::TOTP_WEB_SCHEMA_VERSION, $config->getDatabaseVersion());
        self::assertSame(Version::getVersionStringNormalized(), $config->getAppVersion());
        $schema->assertValid();
        $schema->assertRecoveryValid();
        $schema->assertWebStateValid();

        // Retry after the DDL and its database version were persisted, with app progress still lagging.
        $config->setAppVersion('320.0')->setConfigVersion('320.0');
        $upgrade->upgrade('320.0', $config);
        self::assertSame(Version::getVersionStringNormalized(), $config->getAppVersion());
    }

    #[Test]
    public function offlineRevocationClearsCodesRevivedByRestoringOneBackupSnapshot(): void
    {
        $pdo = $this->isolatedDatabase();
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $schemaFile = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schemaFile->parse() as $statement) {
            $pdo->exec($statement);
        }
        $pdo->exec("INSERT INTO UserGroup (id, name) VALUES (1, 'synthetic')");
        $pdo->exec("INSERT INTO UserProfile (id, name, profile) VALUES (1, 'synthetic', 'profile')");
        $pdo->exec("INSERT INTO User (id, name, userGroupId, login, pass, userProfileId, hashSalt) VALUES
            (1, 'first', 1, 'first', 'synthetic hash', 1, 'synthetic salt'),
            (2, 'second', 1, 'second', 'synthetic hash', 1, 'synthetic salt')");
        $storage = $this->storage($pdo);
        $events = $this->createStub(EventDispatcherInterface::class);
        $database = new Database($storage, $events);
        (new TotpEnrollmentSchema($database, new QueryFactoryAdapter()))->assertValid();
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn(self::OLD);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $this->createStub(RequestLockPort::class), new Crypt());
        $first = new TotpEnrollment(1, true, 'active synthetic seed');
        $second = new TotpEnrollment(2, false, 'inactive synthetic seed');
        $enrollments->create($first);
        $enrollments->create($second);
        $requestLock = $this->createStub(RequestLockPort::class);
        $requestLock->method('isActive')->willReturn(true);
        $recovery = new TotpRecoveryStorage($storage, $requestLock, new HashServiceAdapter(), $enrollments);
        $initial = $recovery->currentVersion(1);
        self::assertNotNull($initial);
        $codes = $recovery->regenerate(...self::mutation($initial));
        self::assertNotNull($codes);
        $version = $recovery->currentVersion(1);
        self::assertNotNull($version);
        self::assertTrue($recovery->consume($version, $codes[0]));
        $inactive = $recovery->currentVersion(2);
        self::assertNotNull($inactive);
        self::assertNotNull($recovery->regenerate(...self::mutation($inactive)));
        $pdo->exec("UPDATE User SET isDisabled = 1 WHERE id = 2");
        $pdo->exec("INSERT INTO Config (parameter, value) VALUES ('syntheticSitePolicy', 'mandatory')");
        $insertConfig = $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?)');
        $oldHash = Hash::hashMasterKey(self::OLD);
        $insertConfig->execute(['masterPwd', $oldHash]);
        $insertConfig->execute(['masterPasswordActivityLock', '1']);
        $insertConfig->execute(['lastupdatempass', '1']);
        $before = $this->rows($pdo);

        $config = new ConfigData();
        $config->setDbName($pdo->query('SELECT DATABASE()')->fetchColumn());
        $config->setDbHost((string)getenv('DB_SERVER'));
        $config->setDbUser('root');
        $config->setDbPass((string)getenv('DB_PASS'));
        $config->setInstalled(true);
        $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $config->getDbName(), 'root', getenv('DB_PASS') ?: '');
        $writer->exec('SET innodb_lock_wait_timeout = 1');
        $competing = new TotpRecoveryStorage($this->storage($writer), $requestLock, new HashServiceAdapter(), $enrollments);
        $queries = new QueryFactoryAdapter();
        $queryFactory = $this->createStub(QueryFactoryInterface::class);
        $regenerated = false;
        $queryFactory->method('buildQuery')->willReturnCallback(
            static function (string $sql, array $values) use ($queries, $competing, $version, $codes, &$regenerated): QueryInterface {
                if ($sql === 'SELECT * FROM `TotpRecoverySet`') {
                    self::assertTrue($competing->consume($version, $codes[1]));
                    self::assertNotNull($competing->regenerate(...self::mutation($version)));
                    $regenerated = true;
                }

                return $queries->buildQuery($sql, $values);
            }
        );
        $queryFactory->method('buildQueryData')->willReturnCallback($queries->buildQueryData(...));
        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $backupDirectory = sys_get_temp_dir() . '/sp-totp-backup-' . bin2hex(random_bytes(8));
        mkdir($backupDirectory, 0700);
        $fixturePath = $backupDirectory . '/fixture.php';
        $inspectPath = $backupDirectory . '/inspect.tar';
        file_put_contents($fixturePath, '<?php // synthetic application fixture');
        $files = new BackupFiles(new BackupFileDto(BackupType::app, 'synthetic', $backupDirectory, 'tar'),
            new BackupFileDto(BackupType::db, 'synthetic', $backupDirectory, 'sql'));
        $backup = new BackupFile($configFile, $events, $this->context, $database,
            new DatabaseUtil($storage), new FileHandlerFactory(), new ArchiveHandlerFactory(new PhpExtensionChecker()),
            $files, $queryFactory, new \SP\Infrastructure\File\FileSystemAdapter());
        try {
            $backup->doBackup($backupDirectory, $backupDirectory);
            self::assertTrue($regenerated);
            self::assertFalse($pdo->inTransaction());
            self::assertNotEquals($version, $recovery->currentVersion(1));
            $compressed = file_get_contents((string)$files->getDbBackupFileCompressed());
            self::assertIsString($compressed);
            $tar = gzdecode($compressed);
            self::assertIsString($tar);
            file_put_contents($inspectPath, $tar);
            $archive = new PharData($inspectPath);
            $sql = $archive[basename((string)$files->getDbBackupFile())]->getContent();
        } finally {
            @unlink($fixturePath);
            @unlink($inspectPath);
            @unlink($backupDirectory . '/.syspass-backup.lock');
            @unlink((string)$files->getDbBackupFileCompressed());
            @unlink((string)$files->getAppBackupFileCompressed());
            rmdir($backupDirectory);
        }

        self::assertStringContainsString('CREATE TABLE `TotpEnrollment`', $sql);
        self::assertSame(2, substr_count($sql, 'INSERT INTO `TotpEnrollment`'));
        self::assertStringContainsString('CREATE TABLE `TotpRecoverySet`', $sql);
        self::assertStringContainsString('CREATE TABLE `TotpRecoveryVerifier`', $sql);
        self::assertStringNotContainsString($codes[1], $sql);
        $lock = new MasterPasswordRequestLock($config, new PDOWrapper());
        $validatedKeys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $config);
        $validatedEnrollments = new TotpEnrollmentStorage($storage, $validatedKeys, $lock, new Crypt());
        $rotation = $this->masterPasswordRotation(
            $storage,
            $lock,
            $validatedEnrollments,
            $this->createStub(AccountMasterPasswordService::class)
        );
        $rotation->changeMasterPassword(new UpdateMasterPassRequest(self::OLD, self::NEW, $oldHash));
        self::assertTrue($rotation->checkMasterPassword(self::NEW));
        self::assertFalse($rotation->checkMasterPassword(self::OLD));

        $restore = static function () use ($pdo, $sql): void {
            $dump = new MysqlFileParser(new InMemoryFileHandler(content: $sql));
            foreach ($dump->parse() as $statement) {
                $pdo->exec($statement);
            }
        };
        $restore();
        self::assertSame($before, $this->rows($pdo));
        self::assertEquals($first, $enrollments->find(1));
        self::assertEquals($second, $enrollments->find(2));
        self::assertEquals($version, $recovery->currentVersion(1));
        self::assertFalse($recovery->consume($version, $codes[0]));
        self::assertTrue($recovery->consume($version, $codes[1]));
        self::assertTrue($recovery->consume($version, $codes[2]));

        // Import again so revocation receives the same unmodified snapshot.
        $restore();
        $restoredRecovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $validatedEnrollments);
        $tester = new CommandTester(new RevokeRestoredCodesCommand($validatedKeys, $restoredRecovery, new NullLogger(), $configFile));
        $lock->acquire();
        try {
            $tester->setInputs([self::NEW]);
            self::assertSame(1, $tester->execute(['--offline' => true]));
            self::assertSame(19, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
            self::assertFalse($restoredRecovery->restoredCodesAreRevoked());

            $pdo->exec("CREATE TRIGGER interrupt_revocation BEFORE DELETE ON TotpRecoverySet FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic interruption'");
            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute(['--offline' => true]));
            self::assertFalse($pdo->inTransaction());
            self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoverySet')->fetchColumn());
            self::assertSame(19, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
            $pdo->exec('DROP TRIGGER interrupt_revocation');

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $tester->setInputs([self::OLD]);
                self::assertSame(0, $tester->execute(['--offline' => true]));
            }
            $tester->setInputs([self::OLD]);
            self::assertSame(0, $tester->execute(['--offline' => true, '--verify-only' => true]));
        } finally {
            $lock->release();
        }
        self::assertFalse($recovery->consume($version, $codes[1]));
        self::assertFalse($recovery->consume($version, $codes[2]));
        self::assertSame($before, $this->rows($pdo));
        self::assertEquals($first, $enrollments->find(1));
        self::assertEquals($second, $enrollments->find(2));
        self::assertSame('mandatory', $pdo->query("SELECT value FROM Config WHERE parameter = 'syntheticSitePolicy'")->fetchColumn());
    }

    #[Test]
    #[TestWith(['corrupt', 'Unable to decrypt TOTP enrollment'])]
    #[TestWith(['foreign owner', 'Invalid TOTP enrollment payload'])]
    #[TestWith(['config failure', 'synthetic write failure'])]
    #[TestWith(['enrollment write failure', 'Unable to rotate TOTP enrollment'])]
    #[TestWith(['missing table', 'TotpEnrollment'])]
    #[TestWith(['nontransactional table', 'requires InnoDB'])]
    #[TestWith(['wrong password', 'current master password does not match'])]
    #[TestWith(['other connection', 'requires the master password transaction'])]
    public function failedRotationPreservesExistingDataAndHash(string $failure, string $message): void
    {
        [$pdo, $lock, $keys, $enrollments, $rotation, $request, $other] = $this->fixture($failure === 'other connection');
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'first synthetic seed'));
            $enrollments->create(new TotpEnrollment(2, false, 'second synthetic seed'));
        } finally {
            $keys->clear();
            $lock->release();
        }

        switch ($failure) {
            case 'corrupt':
                $pdo->exec("UPDATE TotpEnrollment SET payload = 'broken' WHERE userId = 2");
                break;
            case 'foreign owner':
                $first = $this->rows($pdo)[0];
                $pdo->prepare('UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = 2')
                    ->execute([$first['payload'], $first['protectedKey']]);
                break;
            case 'config failure':
                $pdo->exec("CREATE TRIGGER reject_master_update BEFORE UPDATE ON Config FOR EACH ROW
                    BEGIN
                        IF NEW.parameter = 'lastupdatempass' THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic write failure';
                        END IF;
                    END");
                break;
            case 'enrollment write failure':
                $pdo->exec("CREATE TRIGGER reject_enrollment_update BEFORE UPDATE ON TotpEnrollment FOR EACH ROW
                    BEGIN
                        IF NEW.userId = 2 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic write failure';
                        END IF;
                    END");
                break;
            case 'missing table':
                $pdo->exec('RENAME TABLE TotpEnrollment TO SavedEnrollment');
                break;
            case 'nontransactional table':
                $pdo->exec('ALTER TABLE TotpEnrollment DROP FOREIGN KEY fk_TotpEnrollment_userId');
                $pdo->exec('ALTER TABLE TotpEnrollment ENGINE=MyISAM');
                break;
            case 'wrong password':
                $request = new UpdateMasterPassRequest('wrong synthetic password', self::NEW, $request->getCurrentHash());
                break;
        }

        $table = $failure === 'missing table' ? 'SavedEnrollment' : 'TotpEnrollment';
        $before = $this->rows($pdo, $table);
        if ($failure === 'other connection') {
            $other->beginTransaction();
        }
        try {
            $this->assertRejected(static fn() => $rotation->changeMasterPassword($request), $message);
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame($before, $this->rows($pdo, $table));
        self::assertSame('old', $pdo->query('SELECT value FROM Account WHERE id = 1')->fetchColumn());
        self::assertSame($request->getCurrentHash(), $pdo->query("SELECT value FROM Config WHERE parameter = 'masterPwd'")->fetchColumn());
    }

    /** @param callable(resource, int): void $duringWait */
    private function withReplacementWorker(PDO $pdo, callable $duringWait): void
    {
        $worker = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/RecoveryMutationWorker.inc'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($worker);
        [$input, $output, $errors] = $pipes;
        stream_set_timeout($output, 25);
        stream_set_blocking($errors, false);
        $exited = false;
        try {
            fwrite($input, $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n");
            $ready = fgets($output);
            $threadId = (int)$ready;
            self::assertGreaterThan(0, $threadId, (string)$ready . stream_get_contents($errors));
            try {
                $duringWait($input, $threadId);
            } catch (\Throwable $failure) {
                $diagnostic = stream_get_contents($errors);
                if ($diagnostic !== false && $diagnostic !== '') {
                    throw new \RuntimeException($diagnostic, 0, $failure);
                }
                throw $failure;
            }
            $result = fgets($output);
            self::assertSame("denied\n", $result, (string)stream_get_contents($errors));
            $exited = true;
        } finally {
            if (!$exited) {
                proc_terminate($worker);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exitCode = proc_close($worker);
        }
        self::assertSame(0, $exitCode);
    }

    /** @param resource $input */
    private function startReplacement(
        $input,
        TotpRecoveryVersion $version,
        int $primary,
        int $factor,
        ?int $confirmedStep = null,
    ): void {
        $request = json_encode(
            [$version->enrollmentGeneration, $version->setGeneration, $primary, $factor, $confirmedStep],
            JSON_THROW_ON_ERROR
        );
        fwrite($input, $request . "\n");
    }

    private function awaitLockingRead(PDO $blocker, int $waitingThread, string $queryPattern, int $timeoutSeconds = 4): void
    {
        // MariaDB 10.3 can omit waiting locking reads from INNODB_LOCK_WAITS.
        // The exact read cannot finish while this connection holds its target row.
        $wait = $blocker->prepare(
            'SELECT 1 FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO LIKE ?'
        );
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
        do {
            $wait->execute([$waitingThread, $queryPattern]);
            $blocked = $wait->fetchColumn() !== false;
            $wait->closeCursor();
            if ($blocked) {
                return;
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        self::fail('The competing mutation did not reach the expected locking read');
    }

    private function recovery(PDO $pdo, RequestLockPort $lock, TotpEnrollmentStorage $enrollments): TotpRecoveryStorage
    {
        $this->installRecoverySchema($pdo);

        return new TotpRecoveryStorage($this->storage($pdo), $lock, new HashServiceAdapter(), $enrollments);
    }

    private function installRecoverySchema(PDO $pdo): void
    {
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/40026112702.sql');
        foreach ($schema->parse('$$') as $statement) {
            $pdo->exec($statement);
        }
    }

    private function installWebSchema(PDO $pdo): void
    {
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/40026112801.sql');
        foreach ($schema->parse('$$') as $statement) {
            $pdo->exec($statement);
        }
    }

    /** @return array{int, string, TotpMutationProof} */
    private static function mutation(TotpRecoveryVersion $version): array
    {
        $now = time();

        return [
            $version->userId,
            'session-a',
            new TotpMutationProof($version, 'session-a', TotpMutationPurpose::Recovery, $now, $now),
        ];
    }

    /** @return array{PDO, RequestLockPort, ValidatedMasterKeyStore, TotpEnrollmentStorage, MasterPass, UpdateMasterPassRequest, PDO} */
    private function fixture(bool $wrongConnection = false): array
    {
        $pdo = $this->isolatedDatabase();
        $pdo->exec('SET innodb_lock_wait_timeout = 1');
        foreach (['Account', 'AccountHistory', 'CustomFieldData', 'PluginData', 'AuthToken'] as $table) {
            $pdo->exec("CREATE TABLE `$table` (id INT PRIMARY KEY, value VARCHAR(100)) ENGINE=InnoDB");
        }
        $pdo->exec("INSERT INTO Account VALUES (1, 'old')");
        $pdo->exec('CREATE TABLE Config (parameter VARCHAR(50) PRIMARY KEY, value VARCHAR(255)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE User (id SMALLINT UNSIGNED PRIMARY KEY, isDisabled TINYINT DEFAULT 0) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO User (id) VALUES (1), (2), (3)');
        $file = $this->createStub(FileHandlerInterface::class);
        $lines = file(dirname(__DIR__, 4) . '/schemas/40026112701.sql');
        self::assertIsArray($lines);
        $file->method('read')->willReturnCallback(static fn() => yield from $lines);
        $queries = iterator_to_array((new MysqlFileParser($file))->parse('$$'));
        self::assertCount(1, $queries);
        $pdo->exec($queries[0]);
        $pdo->exec($queries[0]);

        $oldHash = Hash::hashMasterKey(self::OLD);
        $insert = $pdo->prepare('INSERT INTO Config VALUES (?, ?)');
        $insert->execute(['masterPwd', $oldHash]);
        $insert->execute(['masterPasswordActivityLock', '1']);
        $insert->execute(['lastupdatempass', '1']);

        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $separate = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $databaseName, 'root', getenv('DB_PASS') ?: '');
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('isInstalled')->willReturn(true);
        $wrapper = $this->createStub(PDOWrapper::class);
        $wrapper->method('build')->willReturn($separate);
        $lock = new MasterPasswordRequestLock($configData, $wrapper);
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $configData);
        $storage = $this->createStub(DbStorageHandler::class);
        $storage->method('getConnection')->willReturn($pdo);
        $storage->method('getDriver')->willReturn(DbStorageDriver::mysql);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
        $rotationAdapter = $enrollments;
        if ($wrongConnection) {
            $otherStorage = $this->createStub(DbStorageHandler::class);
            $otherStorage->method('getConnection')->willReturn($separate);
            $rotationAdapter = new TotpEnrollmentStorage($otherStorage, $keys, $lock, new Crypt());
        }
        $accounts = $this->createStub(AccountMasterPasswordService::class);
        $accounts->method('updateMasterPassword')->willReturnCallback(
            static fn() => $pdo->exec("UPDATE Account SET value = 'new' WHERE id = 1")
        );
        $rotation = $this->masterPasswordRotation($storage, $lock, $rotationAdapter, $accounts);

        return [$pdo, $lock, $keys, $enrollments, $rotation, new UpdateMasterPassRequest(self::OLD, self::NEW, $oldHash), $separate];
    }

    private function masterPasswordRotation(
        DbStorageHandler $storage,
        RequestLockPort $lock,
        TotpEnrollmentStorage $enrollments,
        AccountMasterPasswordService $accounts
    ): MasterPass {
        $events = $this->createStub(EventDispatcherInterface::class);
        $db = new Database($storage, $events, $lock);
        $queryFactory = new QueryFactory('mysql');
        $repository = new SimpleRepository($db, $this->context, $events, $queryFactory);
        $configRepo = new ConfigRepository($db, $this->context, $events, $queryFactory);
        $config = new Config($this->config, $events, $this->context, $configRepo);

        return new MasterPass($this->config, $events, $this->context, $config, $accounts,
            $this->createStub(CustomFieldCryptService::class), $repository, new MasterPasswordStorageGuard($storage), $enrollments);
    }

    private function storage(PDO $pdo): DbStorageHandler
    {
        $storage = $this->createStub(DbStorageHandler::class);
        $storage->method('getConnection')->willReturn($pdo);
        $storage->method('getDriver')->willReturn(DbStorageDriver::mysql);

        return $storage;
    }

    /** @return list<array{userId: int|string, payload: string, protectedKey: string}> */
    private function rows(PDO $pdo, string $table = 'TotpEnrollment'): array
    {
        return $pdo->query("SELECT * FROM `$table` ORDER BY userId")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the TOTP operation to fail');
        } catch (SPException|PDOException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
