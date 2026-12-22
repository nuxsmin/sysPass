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
use Klein\Response;
use ParagonIE\ConstantTime\Base32;
use PDO;
use PDOException;
use PDOStatement;
use PharData;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use SessionHandlerInterface;
use SP\Core\AppLock;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Context\Stateless;
use SP\Core\Context\StatelessMasterKeyStore;
use SP\Core\Crypt\ValidatedMasterKeyStore;
use SP\Core\PhpExtensionChecker;
use SP\Domain\Account\Ports\AccountMasterPasswordService;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Auth\Providers\Ldap\LdapAuthData;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Config\Services\Config;
use SP\Domain\Config\Services\ConfigFile;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Events\Event;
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
use SP\Domain\Database\Ports\DatabaseInterface;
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
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Services\TotpConfirmation;
use SP\Domain\Totp\Services\TotpRecovery;
use SP\Domain\Totp\UseCases\ResetTotpOfflineUseCase;
use SP\Domain\Upgrade\Services\Upgrade;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User as UserModel;
use SP\Infrastructure\Common\Repositories\SimpleRepository;
use SP\Infrastructure\Config\Repositories\Config as ConfigRepository;
use SP\Infrastructure\Crypt\MasterPasswordRequestLock;
use SP\Infrastructure\Crypt\MasterPasswordStorageGuard;
use SP\Infrastructure\Database\Database;
use SP\Infrastructure\Database\DatabaseFileFactory;
use SP\Infrastructure\Database\DatabaseUtil;
use SP\Infrastructure\Database\MysqlFileParser;
use SP\Infrastructure\Database\PDOWrapper;
use SP\Infrastructure\Database\PreparedSql;
use SP\Infrastructure\Database\QueryFactoryAdapter;
use SP\Infrastructure\File\ArchiveHandlerFactory;
use SP\Infrastructure\File\FileCache;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\File\FileHandlerFactory;
use SP\Infrastructure\File\XmlFileStorage;
use SP\Infrastructure\Security\Repositories\Eventlog;
use SP\Infrastructure\Totp\TotpEnrollmentSchema;
use SP\Infrastructure\Totp\TotpEnrollmentStorage;
use SP\Infrastructure\Totp\TotpRecoveryStorage;
use SP\Infrastructure\User\Repositories\User as UserRepository;
use SP\Modules\Cli\Commands\Totp\RevokeRestoredCodesCommand;
use SP\Modules\Cli\Commands\Totp\ResetLastAdministratorCommand;
use SP\Modules\Web\Controllers\Login\LocalTotpChallenge;
use SP\Modules\Web\Controllers\Login\UatPendingKeyStore;
use SP\Tests\Generators\ConfigDataGenerator;
use SP\Tests\Infrastructure\Crypt\IsolatedMasterPasswordDatabase;
use SP\Tests\IntegrationTestCase;
use SP\Tests\Stubs\InMemoryFileHandler;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
final class TotpEnrollmentMariaDbTest extends IntegrationTestCase
{
    use IsolatedMasterPasswordDatabase {
        tearDown as private tearDownDatabase;
    }

    private const OLD = 'synthetic old master password';
    private const NEW = 'synthetic new master password';
    private const ADMIN_PASSWORD = 'synthetic administrator password';

    private Context $context;
    private ConfigFileService $config;
    private PreparedSql $preparedSql;
    private ?string $restoreSessionRoot = null;
    private ?RestoreIngress $restoreIngress = null;
    /** @var array<string, string> */
    private array $restoreCompletionCookies = [];
    private array $restorePendingCookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparedSql = new PreparedSql($this->createStub(EventDispatcherInterface::class));
        $this->context = new Stateless();
        $this->context->initialize();
        $this->context->setUserData(new UserDto(id: 1, login: 'synthetic'));
        $this->config = self::createStub(ConfigFileService::class);
        $this->config->method('getConfigData')->willReturn(ConfigDataGenerator::factory()->buildConfigData());
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreIngress?->close();
            if ($this->restoreSessionRoot !== null) {
                SessionLifecycleHandler::destroyIfActive();
                foreach (['before', 'after'] as $namespace) {
                    $path = $this->restoreSessionRoot . '/' . $namespace;
                    foreach (glob($path . '/sess_*') as $file) {
                        unlink($file);
                    }
                    rmdir($path);
                }
                foreach (['config.xml', 'config.cache', 'maintenance.lock'] as $file) {
                    $path = $this->restoreSessionRoot . '/' . $file;
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
                rmdir($this->restoreSessionRoot);
            }
        } finally {
            $this->tearDownDatabase();
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function disableCommitsSessionRevocationAndAuditWithEnrollmentAndCodes(bool $administrator): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $this->installWebSchema($pdo);
        $pdo->exec("ALTER TABLE User ADD login VARCHAR(50), ADD isAdminApp TINYINT DEFAULT 0, ADD pass VARCHAR(255), ADD isChangePass TINYINT DEFAULT 0");
        $pdo->exec("UPDATE User SET pass = 'synthetic original verifier'");
        $pdo->exec("UPDATE User SET login = 'administrator', isAdminApp = 1 WHERE id = 1");
        $pdo->exec("UPDATE User SET login = 'target' WHERE id = 2");
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schema->parse() as $statement) {
            if (str_starts_with($statement, 'CREATE TABLE `EventLog`')) {
                $pdo->exec($statement);
            }
        }

        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $actorId = $administrator ? 1 : 2;
            $seed = 'synthetic enrolled seed';
            foreach ([1, 2] as $userId) {
                $enrollments->create(new TotpEnrollment($userId, true, $seed));
            }
            $targetVersion = $recovery->currentVersion(2);
            self::assertNotNull($targetVersion);
            $codes = $recovery->regenerate(...self::mutation($targetVersion));
            self::assertNotNull($codes);
            $targetVersion = $recovery->currentVersion(2);
            self::assertNotNull($targetVersion);
            self::assertTrue($recovery->reserveAttempt(2));
            $verify = new TotpRecovery($enrollments, $recovery, $recovery, new TotpConfirmation(), $recovery);
            $code = self::authenticatorCode($seed);
            $actorVersion = $verify->verifyAuthenticator($actorId, $code);
            self::assertNotNull($actorVersion);
            self::assertNull($verify->verifyAuthenticator($actorId, $code), 'A consumed sign-in step cannot authorize disable again');
            $now = time();
            $proof = new TotpMutationProof(
                $actorVersion, 'current-session', TotpMutationPurpose::PasswordAndAuthenticator, $now, $now,
                TotpMutationProof::credentialRevision('synthetic original verifier'),
            );
            $command = new DisableTotpCommand($actorId, 2, $administrator ? 'target' : null, '127.0.0.1', null, 'current-session', $proof);

            $pdo->exec('DELETE FROM TotpPolicy WHERE id = 1');
            $this->assertRejected($recovery->current(...), 'TOTP policy is unavailable');
            $this->assertRejected(static fn() => $recovery->disable($command), 'TOTP policy is unavailable');
            self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM TotpPolicy')->fetchColumn());
            $pdo->exec("INSERT INTO TotpPolicy (id, mandatory, sessionGeneration) VALUES (1, 2, '')");
            $this->assertRejected($recovery->current(...), 'TOTP policy is unavailable');
            $this->assertRejected(static fn() => $recovery->disable($command), 'TOTP policy is unavailable');
            self::assertEquals($targetVersion, $recovery->currentVersion(2));
            self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.disable'")->fetchColumn());
            $pdo->exec('UPDATE TotpPolicy SET mandatory = 0 WHERE id = 1');

            $pdo->prepare('UPDATE User SET pass = ? WHERE id = ?')->execute(['synthetic changed verifier', $actorId]);
            $this->assertRejected(static fn() => $recovery->disable($command), 'Authenticator disable proof is no longer valid');
            $pdo->prepare('UPDATE User SET pass = ? WHERE id = ?')->execute(['synthetic original verifier', $actorId]);
            $staleProof = new TotpMutationProof(
                $actorVersion->nextSet(), 'current-session', TotpMutationPurpose::PasswordAndAuthenticator, $now, $now,
                TotpMutationProof::credentialRevision('synthetic original verifier'),
            );
            $staleCommand = new DisableTotpCommand($actorId, 2, $command->verifiedLogin, '127.0.0.1', null, 'current-session', $staleProof);
            $this->assertRejected(static fn() => $recovery->disable($staleCommand), 'Authenticator disable proof is no longer valid');
            $pdo->prepare('UPDATE User SET isChangePass = 1 WHERE id = ?')->execute([$actorId]);
            self::assertFalse($recovery->disable($command));
            $pdo->prepare('UPDATE User SET isChangePass = 0 WHERE id = ?')->execute([$actorId]);

            if ($administrator) {
                $pdo->exec("UPDATE User SET login = 'renamed-target' WHERE id = 2");
                self::assertFalse($recovery->disable($staleCommand));
                $pdo->exec("UPDATE User SET login = 'target' WHERE id = 2");
                $pdo->exec('UPDATE User SET isAdminApp = 0 WHERE id = 1');
                self::assertFalse($recovery->disable($staleCommand));
                $pdo->exec('UPDATE User SET isAdminApp = 1 WHERE id = 1');
            }
            $pdo->exec('UPDATE User SET isDisabled = 1 WHERE id = 2');
            self::assertFalse($recovery->disable($command));
            $pdo->exec('UPDATE User SET isDisabled = 0 WHERE id = 2');

            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
            $writer->beginTransaction();
            try {
                $writer->query('SELECT id FROM User WHERE id = 2 FOR UPDATE')->closeCursor();
                $this->assertRejected(static fn() => $recovery->disable($command), 'Unable to update TOTP recovery storage');
            } finally {
                $writer->rollBack();
            }

            $pdo->exec("CREATE TRIGGER fail_disable_audit BEFORE INSERT ON EventLog
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'");
            $this->assertRejected(static fn() => $recovery->disable($command), 'Unable to update TOTP recovery storage');
            self::assertSame(10, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier WHERE userId = 2')->fetchColumn());
            self::assertEquals($targetVersion, $recovery->currentVersion(2));
            self::assertNull($recovery->sessionGeneration(2));
            $pdo->exec('DROP TRIGGER fail_disable_audit');

            self::assertTrue($recovery->disable($command));
            self::assertFalse($recovery->disable($command));
            self::assertNull($enrollments->find(2));
            self::assertNull($recovery->resetMarker(2));
            self::assertNotNull($recovery->sessionGeneration(2));
            if ($administrator) {
                self::assertNull($recovery->sessionGeneration(1));
            }
            self::assertFalse($recovery->consume($targetVersion, $codes[0]));
            $this->assertRejected(
                static fn() => $recovery->withSignInState($targetVersion, static fn() => self::fail('Stale login completion')),
                'Unable to update TOTP recovery storage',
            );
            $audits = $pdo->query("SELECT userId, description FROM EventLog WHERE action = 'totp.disable'")->fetchAll(PDO::FETCH_ASSOC);
            self::assertCount(1, $audits);
            self::assertSame($actorId, (int)$audits[0]['userId']);
            $details = json_decode($audits[0]['description'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $details['targetUserId']);
            self::assertSame($administrator ? 'web_administrator' : 'web_self_service', $details['authorization']);
            self::assertSame('authenticator_disabled', $details['result']);
            self::assertEqualsCanonicalizing(['operationId', 'targetUserId', 'authorization', 'result'], array_keys($details));
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function administratorResetRequiresCurrentAuthorityAndCommitsWithItsAudit(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $this->installWebSchema($pdo);
        $pdo->exec("ALTER TABLE User ADD login VARCHAR(50), ADD isAdminApp TINYINT DEFAULT 0");
        $pdo->exec("UPDATE User SET login = 'administrator', isAdminApp = 1 WHERE id = 1");
        $pdo->exec("UPDATE User SET login = 'target' WHERE id = 2");
        $pdo->exec("UPDATE User SET login = 'ordinary' WHERE id = 3");
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schema->parse() as $statement) {
            if (str_starts_with($statement, 'CREATE TABLE `EventLog`')) {
                $pdo->exec($statement);
            }
        }
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollment = new TotpEnrollment(2, true, 'synthetic previous seed');
            $enrollments->create($enrollment);
            $enrollments->create(new TotpEnrollment(3, false, 'synthetic inactive seed'));
            self::assertFalse($recovery->revokeByAdministrator(1, 3, 'ordinary', '127.0.0.1', null));
            $version = $recovery->currentVersion(2);
            self::assertNotNull($version);
            $codes = $recovery->regenerate(...self::mutation($version));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(2);
            self::assertNotNull($version);
            self::assertFalse($recovery->revokeByAdministrator(3, 2, 'target', '127.0.0.1', null));
            self::assertFalse($recovery->revokeByAdministrator(1, 2, 'stale-login', '127.0.0.1', null));
            self::assertTrue($recovery->revokeByAdministrator(1, 2, 'target', '127.0.0.1', null));
            self::assertEquals($enrollment, $enrollments->find(2));
            self::assertNull($recovery->resetMarker(2));
            self::assertNull($recovery->sessionGeneration(2));
            $revokedVersion = $recovery->currentVersion(2);
            self::assertNotNull($revokedVersion);
            self::assertFalse($recovery->consume($revokedVersion, $codes[0]));
            self::assertNull($recovery->regenerate(...self::mutation($version)));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.revoke_codes'")->fetchColumn());
            $codes = $recovery->regenerate(...self::mutation($revokedVersion));
            self::assertNotNull($codes);
            $version = $recovery->currentVersion(2);
            self::assertNotNull($version);
            $before = $this->rows($pdo, 'TotpRecoveryVerifier');
            $pdo->exec('UPDATE User SET isDisabled = 1 WHERE id = 2');
            $targetBeforeReset = $pdo->query('SELECT * FROM User WHERE id = 2')->fetch(PDO::FETCH_ASSOC);
            self::assertCount(10, $before);
            self::assertFalse($recovery->resetByAdministrator(3, 2, 'target', '127.0.0.1', null));
            self::assertFalse($recovery->resetByAdministrator(1, 1, 'administrator', '127.0.0.1', null));
            self::assertFalse($recovery->resetByAdministrator(1, 2, 'different', '127.0.0.1', null));

            $pdo->exec("CREATE TRIGGER fail_reset_audit BEFORE INSERT ON EventLog
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'");
            $this->assertRejected(
                static fn() => $recovery->resetByAdministrator(1, 2, 'target', '127.0.0.1', null),
                'Unable to update TOTP recovery storage'
            );
            self::assertEquals($enrollment, $enrollments->find(2));
            self::assertNull($recovery->resetMarker(2));
            self::assertNull($recovery->sessionGeneration(2));
            self::assertSame($before, $this->rows($pdo, 'TotpRecoveryVerifier'));
            $pdo->exec('DROP TRIGGER fail_reset_audit');

            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
            $writer->beginTransaction();
            try {
                $writer->query('SELECT id FROM User WHERE id = 2 FOR UPDATE')->closeCursor();
                $this->assertRejected(
                    static fn() => $recovery->resetByAdministrator(1, 2, 'target', '127.0.0.1', null),
                    'Unable to update TOTP recovery storage'
                );
                self::assertNull($recovery->resetMarker(2));
            } finally {
                $writer->rollBack();
            }
            $competing = new TotpRecoveryStorage($this->storage($writer), $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
            $hash = $this->createMock(HashService::class);
            $hash->expects(self::once())->method('checkHashKey')->willReturnCallback(
                static function (string $input, string $verifier) use ($competing, $writer, $targetBeforeReset): bool {
                    self::assertTrue((new HashServiceAdapter())->checkHashKey($input, $verifier));
                    self::assertTrue($competing->resetByAdministrator(1, 2, 'target', '127.0.0.1', null));
                    self::assertSame($targetBeforeReset, $writer->query('SELECT * FROM User WHERE id = 2')->fetch(PDO::FETCH_ASSOC));
                    // An enabled account must also reject the verifier from before the reset.
                    $writer->exec('UPDATE User SET isDisabled = 0 WHERE id = 2');

                    return true;
                }
            );
            $consumer = new TotpRecoveryStorage($this->storage($pdo), $lock, $hash, $enrollments, $this->preparedSql);
            self::assertFalse($consumer->consume($version, $codes[0]));
            self::assertNull($enrollments->find(2));
            self::assertNotNull($recovery->resetMarker(2));
            self::assertSame(bin2hex($recovery->resetMarker(2)), $recovery->sessionGeneration(2));
            self::assertTrue($recovery->restoredCodesAreRevoked());
            self::assertNull($recovery->regenerate(...self::mutation($version)));
            self::assertSame(1, (int)$pdo->query("SELECT userId FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
            self::assertFalse($recovery->resetByAdministrator(1, 2, 'target', '127.0.0.1', null));
            self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM EventLog')->fetchColumn());
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    #[TestWith(['web-reset'])]
    #[TestWith(['offline-reset'])]
    public function activeResetFencesRegenerationAndMasterPasswordRotation(string $mode): void
    {
        $pdo = $this->isolatedDatabase();
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schema->parse() as $statement) {
            $pdo->exec($statement);
        }
        $pdo->exec("INSERT INTO UserGroup (id, name) VALUES (1, 'synthetic')");
        $pdo->exec("INSERT INTO UserProfile (id, name, profile) VALUES (1, 'synthetic', '{}')");
        $pdo->exec("INSERT INTO User (id, name, login, pass, hashSalt, userGroupId, userProfileId, isAdminApp) VALUES
            (1, 'operator', 'operator', '', '', 1, 1, 1), (2, 'target', 'target', '', '', 1, 1, 1)");
        $oldHash = Hash::hashMasterKey(self::OLD);
        $pdo->prepare("INSERT INTO Config (parameter, value) VALUES ('masterPwd', ?), ('masterPasswordActivityLock', '1')")
            ->execute([$oldHash]);
        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $dsn = 'mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database;
        $barrier = new PDO($dsn, 'root', getenv('DB_PASS') ?: '');
        $pdo->exec('SET innodb_lock_wait_timeout = 1');
        $config = (new ConfigData())->setDbHost((string)getenv('DB_SERVER'))->setDbName($database)
            ->setDbPort(3306)->setDbUser('root')->setDbPass(getenv('DB_PASS') ?: '')->setInstalled(true);
        $storage = $this->storage($pdo);
        $lock = new MasterPasswordRequestLock($config, new PDOWrapper());
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $config);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
        $recovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(2, true, 'synthetic recovery seed'));
            $version = $recovery->currentVersion(2);
            self::assertNotNull($version);
            if ($mode === 'offline-reset') {
                $recovery->revokeRestoredCodes();
            }
        } finally {
            $keys->clear();
            $lock->release();
        }

        $worker = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/RecoveryMutationWorker.inc', $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($worker);
        [$input, $output, $errors] = $pipes;
        stream_set_timeout($output, 25);
        stream_set_blocking($errors, false);
        try {
            // Block the audit insert after the reset has changed enrollment, codes, and session generation.
            $barrier->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $barrier->beginTransaction();
            $barrier->query('SELECT id FROM EventLog WHERE id >= 1 FOR UPDATE')->closeCursor();
            fwrite($input, $database . "\n");
            $threadId = (int)fgets($output);
            self::assertGreaterThan(0, $threadId, (string)stream_get_contents($errors));
            fwrite($input, "start\n");
            $this->awaitLockingRead($pdo, $threadId, 'INSERT INTO EventLog%');
            self::assertNull($recovery->sessionGeneration(2));

            $lock->acquire();
            try {
                $this->assertRejected(
                    static fn() => $recovery->regenerate(...self::mutation($version)),
                    'Unable to update TOTP recovery storage'
                );
                self::assertFalse($pdo->inTransaction());
            } finally {
                $lock->release();
            }
            $rotation = $this->masterPasswordRotation(
                $storage, $lock, $enrollments, $this->createStub(AccountMasterPasswordService::class)
            );
            $this->assertRejected(
                static fn() => $rotation->changeMasterPassword(new UpdateMasterPassRequest(self::OLD, self::NEW, $oldHash)),
                'Master password activity is busy'
            );
            self::assertFalse($pdo->inTransaction());
            $barrier->rollBack();
            self::assertSame("committed\n", fgets($output), (string)stream_get_contents($errors));
        } finally {
            if ($barrier->inTransaction()) {
                $barrier->rollBack();
            }
            proc_terminate($worker);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($worker);
        }
        $lock->acquire();
        try {
            self::assertNull($recovery->regenerate(...self::mutation($version)));
            self::assertNotNull($recovery->sessionGeneration(2));
            self::assertSame(bin2hex($recovery->resetMarker(2)), $recovery->sessionGeneration(2));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
            self::assertTrue($rotation->checkMasterPassword(self::OLD));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function webAttemptsAreSharedAndResetConfirmationConsumesTheMarker(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        // Model the durable state that the later administrator reset will create.
        $this->installWebSchema($pdo);
        $pdo->exec('ALTER TABLE User ADD login VARCHAR(64)');
        $pdo->exec("UPDATE User SET login = 'user1' WHERE id = 1");
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schema->parse() as $statement) {
            if (str_starts_with($statement, 'CREATE TABLE `EventLog`')) {
                $pdo->exec($statement);
            }
        }
        $marker = random_bytes(16);
        $pdo->prepare('INSERT INTO TotpWebState (userId, resetMarker) VALUES (1, ?)')->execute([$marker]);
        $otherSession = new TotpRecoveryStorage($this->storage($pdo), $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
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
            self::assertNull($recovery->confirmReset($enrollment, random_bytes(16), time(), time(), $step, null, '198.51.100.10'));
            self::assertNull($recovery->confirmReset($enrollment, $marker, time(), time() - 300, $step, null, '198.51.100.10'));
            self::assertNull($enrollments->find(1));
            self::assertSame($marker, $recovery->resetMarker(1));
            $pdo->exec("CREATE TRIGGER fail_reset_codes BEFORE INSERT ON TotpRecoveryVerifier
                       FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'");
            $this->assertRejected(
                static fn() => $recovery->confirmReset($enrollment, $marker, time(), time(), intdiv(time(), 30), null, '198.51.100.10'),
                'Unable to update TOTP recovery storage'
            );
            self::assertSame($marker, $recovery->resetMarker(1));
            self::assertNull($enrollments->find(1));
            self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.enroll'")->fetchColumn());
            $pdo->exec('DROP TRIGGER fail_reset_codes');
            $confirmedStep = intdiv(time(), 30);
            $codes = $recovery->confirmReset($enrollment, $marker, time(), time(), $confirmedStep, null, '198.51.100.10');
            self::assertCount(10, $codes);
            self::assertNull($recovery->resetMarker(1));
            $auditRow = $pdo->query("SELECT login, ipAddress, description FROM EventLog WHERE action = 'totp.enroll'")->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($auditRow);
            self::assertSame('user1', $auditRow['login']);
            self::assertSame('198.51.100.10', $auditRow['ipAddress']);
            self::assertStringContainsString('web_reset_or_required', (string)$auditRow['description']);
            self::assertStringContainsString('authenticator_enrolled', (string)$auditRow['description']);
            self::assertNull($recovery->confirmReset($enrollment, $marker, time(), time(), $confirmedStep, null, '198.51.100.10'));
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
    public function resetConfirmationRollsBackTheEnrollmentAndVaultWrapperTogether(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $this->installWebSchema($pdo);
        $pdo->exec('ALTER TABLE User ADD pass VARCHAR(255), ADD mPass VARCHAR(255), ADD mKey VARCHAR(255),
            ADD login VARCHAR(64), ADD ssoLogin VARCHAR(64), ADD lastUpdateMPass INT, ADD isMigrate TINYINT,
            ADD isChangedPass TINYINT, ADD isChangePass TINYINT');
        $pdo->exec("UPDATE User SET login = 'user1', mPass = 'old-wrapper', mKey = 'old-key' WHERE id = 1");
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schema->parse() as $statement) {
            if (str_starts_with($statement, 'CREATE TABLE `EventLog`')) {
                $pdo->exec($statement);
            }
        }
        $marker = random_bytes(16);
        $pdo->prepare('INSERT INTO TotpWebState (userId, resetMarker) VALUES (1, ?)')->execute([$marker]);
        $events = self::createStub(EventDispatcherInterface::class);
        $users = new UserRepository(new Database($this->storage($pdo), $events, $lock), $this->context, $events, new QueryFactory('mysql'));
        $expected = new UserDto(id: 1, mPass: 'old-wrapper', mKey: 'old-key', login: 'user1');

        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $entry = new TotpEnrollment(1, true, 'synthetic atomic seed');
            $commit = static function () use ($users, $expected): void {
                self::assertSame(1, $users->updateMasterPassById(1, 'new-wrapper', 'new-key', $expected));
            };
            $this->assertRejected(static fn() => $recovery->confirmReset(
                $entry, $marker, time(), time(), intdiv(time(), 30),
                static function () use ($commit): void {
                    $commit();
                    throw SPException::error('synthetic wrapper failure');
                },
                '198.51.100.10',
            ), 'synthetic wrapper failure');
            self::assertSame('old-wrapper', $pdo->query('SELECT mPass FROM User WHERE id = 1')->fetchColumn());
            self::assertSame($marker, $recovery->resetMarker(1));
            self::assertNull($enrollments->find(1));
            self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
            self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.enroll'")->fetchColumn());

            self::assertCount(10, $recovery->confirmReset($entry, $marker, time(), time(), intdiv(time(), 30), $commit, '198.51.100.10'));
            self::assertSame('new-wrapper', $pdo->query('SELECT mPass FROM User WHERE id = 1')->fetchColumn());
            self::assertNull($recovery->resetMarker(1));
            self::assertEquals($entry, $enrollments->find(1));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.enroll'")->fetchColumn());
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
    public function regenerationRejectsProofAfterPasswordChange(): void
    {
        [$pdo, $lock, $keys, $enrollments] = $this->fixture();
        $pdo->exec('ALTER TABLE `User` ADD pass VARCHAR(255), ADD isChangePass TINYINT DEFAULT 0');
        $recovery = $this->recovery($pdo, $lock, $enrollments);
        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $enrollments->create(new TotpEnrollment(1, true, 'synthetic seed bytes'));
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            $pdo->exec("UPDATE `User` SET pass = 'synthetic former verifier', isChangePass = 0 WHERE id = 1");
            $now = time();
            $proof = new TotpMutationProof(
                $version, 'session-a', TotpMutationPurpose::PasswordAndAuthenticator, $now, $now,
                TotpMutationProof::credentialRevision('synthetic former verifier'),
            );
            $pdo->exec("UPDATE `User` SET pass = 'synthetic current verifier' WHERE id = 1");
            self::assertTrue($recovery->regenerate(1, 'session-a', $proof) === null);
            self::assertEquals($version, $recovery->currentVersion(1));

            $current = new TotpMutationProof(
                $version, 'session-a', TotpMutationPurpose::PasswordAndAuthenticator, $now, $now,
                TotpMutationProof::credentialRevision('synthetic current verifier'),
            );
            $pdo->exec('UPDATE `User` SET isChangePass = 1 WHERE id = 1');
            self::assertTrue($recovery->regenerate(1, 'session-a', $current) === null);
            self::assertEquals($version, $recovery->currentVersion(1));
            $pdo->exec('UPDATE `User` SET isChangePass = 0 WHERE id = 1');
            self::assertCount(10, $recovery->regenerate(1, 'session-a', $current) ?? []);
        } finally {
            $keys->clear();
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

            $this->withMutationWorker($pdo, function ($input, int $threadId) use (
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
            $this->withMutationWorker(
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
                    $winner = new TotpRecoveryStorage($this->storage($pdo), $fence, new HashServiceAdapter(), $enrollments, $this->preparedSql);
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
        $observed = [];
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('notify')->willReturnCallback(
            static function (string $name, Event $event) use (&$observed, $pdo): never {
                $data = $event->getEventMessage()?->getExtra('telemetry');
                $observed[] = [$name, $data['operation'], $data['outcome'], $pdo->inTransaction()];
                throw new \RuntimeException('synthetic observer failure');
            }
        );
        $this->preparedSql = new PreparedSql($events);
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
            self::assertSame([
                ['database.query', 'totp.recovery.insert_verifier', 'failure', true],
                ['database.transaction.rollback', 'totp.recovery.regenerate', 'success', false],
            ], array_slice($observed, -2));
            self::assertEquals($version, $recovery->currentVersion(1));
            $pdo->exec('DROP TRIGGER reject_verifier_insert');

            $pdo->exec("CREATE TRIGGER reject_verifier_delete BEFORE DELETE ON TotpRecoveryVerifier FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic delete failure'");
            $this->assertRejected(static fn() => $recovery->consume($version, $codes[0]), 'Unable to update TOTP recovery storage');
            self::assertFalse($pdo->inTransaction());
            $pdo->exec('DROP TRIGGER reject_verifier_delete');
            self::assertTrue($recovery->consume($version, $codes[0]));
            self::assertTrue($recovery->consume($version, $codes[9]));
            $replacementCodes = $recovery->regenerate(...$grant);
            self::assertCount(10, $replacementCodes ?? []);
            self::assertSame(
                ['database.transaction.commit', 'totp.recovery.regenerate', 'success', false],
                end($observed)
            );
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
        $competing = new TotpRecoveryStorage($this->storage($writer), $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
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
            $overlapping = new TotpRecoveryStorage($this->storage($pdo), $lock, $hash, $enrollments, $this->preparedSql);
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
        $competing = new TotpRecoveryStorage($this->storage($writer), $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);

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
            $consumer = new TotpRecoveryStorage($this->storage($pdo), $lock, $hash, $enrollments, $this->preparedSql);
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
        $pdo->exec('CREATE TABLE Notification (id INT UNSIGNED PRIMARY KEY, userId SMALLINT UNSIGNED,
            checked TINYINT, sticky TINYINT, onlyAdmin TINYINT) ENGINE=InnoDB');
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
        $pdo->exec('CREATE TABLE TotpWebSessionGeneration (
            userId SMALLINT UNSIGNED PRIMARY KEY, generation VARBINARY(32) NOT NULL) ENGINE=InnoDB');
        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP Web session generation table');
        self::assertSame(UpgradeDatabase::TOTP_WEB_SCHEMA_VERSION, $config->getDatabaseVersion());
        $pdo->exec('DROP TABLE TotpWebSessionGeneration');
        $pdo->exec('INSERT INTO User (id) VALUES (1)');
        $marker = random_bytes(16);
        $pdo->prepare('INSERT INTO TotpWebState (userId, resetMarker) VALUES (1, ?)')->execute([$marker]);
        $pdo->exec('CREATE TABLE TotpPolicy (id TINYINT UNSIGNED PRIMARY KEY, mandatory TINYINT UNSIGNED NOT NULL, sessionGeneration VARCHAR(32) NOT NULL) ENGINE=InnoDB');
        $this->assertRejected(static fn() => $upgrade->upgrade('320.0', $config), 'Incompatible TOTP policy table');
        self::assertSame(UpgradeDatabase::TOTP_WEB_SESSION_SCHEMA_VERSION, $config->getDatabaseVersion());
        $pdo->exec('DROP TABLE TotpPolicy');
        $pdo->exec('INSERT INTO Notification VALUES
            (1, 1, 1, 0, 0), (2, NULL, 1, 1, 0), (3, NULL, 1, 0, 1), (4, 1, 0, 0, 0),
            (5, 1, 1, 1, 0), (6, 1, 1, 0, 1)');
        $upgrade->upgrade('320.0', $config);
        self::assertSame(UpgradeDatabase::NOTIFICATION_REMOVAL_SCHEMA_VERSION, $config->getDatabaseVersion());
        // Simulate retry after DDL and data committed but before the version was saved.
        $config->setDatabaseVersion(UpgradeDatabase::TOTP_POLICY_SCHEMA_VERSION);
        $schemaUpgrade->apply(UpgradeDatabase::NOTIFICATION_READ_SCHEMA_VERSION, $config);
        $pdo->exec('INSERT INTO NotificationDismissal (notificationId, recipientId) VALUES (1, 1)');
        $pdo->exec('INSERT INTO NotificationRemoval (notificationId, removedBy) VALUES (2, 1)');
        $schemaUpgrade->apply(UpgradeDatabase::NOTIFICATION_REMOVAL_SCHEMA_VERSION, $config);
        self::assertSame(1, $pdo->query('SELECT recipientId FROM NotificationDismissal')->fetchColumn());
        self::assertSame(1, $pdo->query('SELECT removedBy FROM NotificationRemoval')->fetchColumn());
        self::assertSame([[1, 1]], $pdo->query('SELECT notificationId, recipientId FROM NotificationRead')->fetchAll(PDO::FETCH_NUM));
        self::assertSame(Version::getVersionStringNormalized(), $config->getAppVersion());
        $schema->assertValid();
        $schema->assertRecoveryValid();
        $schema->assertWebStateValid();
        $schema->assertWebSessionGenerationValid();
        $schema->assertPolicyValid();
        self::assertSame(bin2hex($marker), $pdo->query('SELECT generation FROM TotpWebSessionGeneration WHERE userId = 1')->fetchColumn());

        // Retry after the DDL and its database version were persisted, with app progress still lagging.
        $config->setAppVersion('320.0')->setConfigVersion('320.0');
        $upgrade->upgrade('320.0', $config);
        self::assertSame(Version::getVersionStringNormalized(), $config->getAppVersion());
    }

    #[Test]
    public function administratorResetRequiresTheCurrentActorSessionGeneration(): void
    {
        [$pdo, $lock, $recovery] = $this->offlineResetFixture();
        $lock->acquire();
        try {
            $admittedGeneration = $recovery->sessionGeneration(1);
            self::assertNull($admittedGeneration);
            $currentGeneration = bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (1, ?)')
                ->execute([$currentGeneration]);

            self::assertFalse($recovery->resetByAdministrator(1, 2, 'second', '127.0.0.1', $admittedGeneration));
            self::assertNull($recovery->resetMarker(2));
            self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());

            self::assertTrue($recovery->resetByAdministrator(1, 2, 'second', '127.0.0.1', $currentGeneration));
            self::assertNotNull($recovery->resetMarker(2));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function queuedAdministratorResetIsDeniedAfterTheActorIsReset(): void
    {
        [$pdo, , $recovery] = $this->offlineResetFixture();
        $pdo->exec('UPDATE User SET isAdminApp = 1 WHERE id = 2');
        $oldGeneration = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (1, ?)')
            ->execute([$oldGeneration]);

        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $barrier = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
        $barrier->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $barrier->beginTransaction();
        try {
            $barrier->query('SELECT id FROM EventLog WHERE id >= 1 FOR UPDATE')->closeCursor();
            $this->withMutationWorker($pdo, function ($input, int $threadId) use ($pdo, $barrier, $recovery, $oldGeneration): void {
                fwrite($input, json_encode([2, 1, 'first', null], JSON_THROW_ON_ERROR) . "\n");
                $this->awaitLockingRead($pdo, $threadId, 'INSERT INTO EventLog%');
                self::assertSame($oldGeneration, $recovery->sessionGeneration(1));

                $this->withMutationWorker($pdo, function ($queuedInput, int $queuedThread) use ($pdo, $barrier, $oldGeneration): void {
                    fwrite($queuedInput, json_encode([1, 2, 'second', $oldGeneration], JSON_THROW_ON_ERROR) . "\n");
                    try {
                        // The actor reset holds User 1's lock until its audit insert can proceed.
                        $this->awaitLockingRead($pdo, $queuedThread, 'SELECT login, isDisabled, isAdminApp FROM `User` WHERE id = % FOR UPDATE');
                    } finally {
                        $barrier->rollBack();
                    }
                }, mode: 'web-reset-request');
            }, mode: 'web-reset-request', expected: 'committed');
        } finally {
            if ($barrier->inTransaction()) {
                $barrier->rollBack();
            }
        }

        $currentGeneration = $recovery->sessionGeneration(1);
        self::assertNotNull($currentGeneration);
        self::assertNotSame($oldGeneration, $currentGeneration);
        self::assertNotNull($recovery->resetMarker(1));
        self::assertNull($recovery->resetMarker(2));
        self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
    }

    #[Test]
    public function changingOnlyTheEmptyTargetSetRequiresFreshOfflineResetConfirmation(): void
    {
        [$pdo, $lock, $recovery] = $this->offlineResetFixture();
        $lock->acquire();
        try {
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            $case = $recovery->inspectOfflineReset(1);
            self::assertNotNull($case);

            $pdo->prepare('UPDATE TotpRecoverySet SET setGeneration = ? WHERE userId = 1')
                ->execute([$version->nextSet()->setGeneration]);
            self::assertNotEquals($version, $recovery->currentVersion(1));
            self::assertSame([], $this->rows($pdo, 'TotpRecoveryVerifier'));
            self::assertFalse($recovery->resetLastAdministrator($case, null, null));
            self::assertNull($recovery->resetMarker(1));
            self::assertFalse($recovery->offlineResetWasCommitted(1, $case->operationId));

            $freshCase = $recovery->inspectOfflineReset(1);
            self::assertNotNull($freshCase);
            self::assertTrue($recovery->resetLastAdministrator($freshCase, null, null));
            self::assertTrue($recovery->offlineResetWasCommitted(1, $freshCase->operationId));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function anotherUsersRemainingVerifierBlocksOfflineReset(): void
    {
        [$pdo, $lock, $recovery] = $this->offlineResetFixture();
        $lock->acquire();
        try {
            $targetVersion = $recovery->currentVersion(1);
            self::assertNotNull($targetVersion);
            $case = $recovery->inspectOfflineReset(1);
            self::assertNotNull($case);

            $otherVersion = $recovery->currentVersion(2);
            self::assertNotNull($otherVersion);
            self::assertNotNull($recovery->regenerate(...self::mutation($otherVersion)));
            $pdo->exec('DELETE FROM TotpRecoveryVerifier WHERE userId = 2 AND slot <> 1');
            self::assertSame([2], array_map('intval', array_column($this->rows($pdo, 'TotpRecoveryVerifier'), 'userId')));
            self::assertEquals($targetVersion, $recovery->currentVersion(1));
            self::assertNull($recovery->inspectOfflineReset(1));
            self::assertFalse($recovery->resetLastAdministrator($case, null, null));
            self::assertNull($recovery->resetMarker(1));
            self::assertFalse($recovery->offlineResetWasCommitted(1, $case->operationId));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function offlineResetCanBeVerifiedByOperationIdAfterClearingTheEventLog(): void
    {
        [$pdo, $lock, $recovery] = $this->offlineResetFixture();
        $events = $this->createStub(EventDispatcherInterface::class);
        $database = new Database($this->storage($pdo), $events);
        $eventlog = new Eventlog($database, $this->context, $events, new QueryFactory('mysql'));
        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn((new ConfigData())->setInstalled(true));
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $config->getConfigData());
        $reset = new CommandTester(new ResetLastAdministratorCommand(
            $keys, $recovery, new ResetTotpOfflineUseCase($recovery), new NullLogger(), $config
        ));
        $arguments = ['userId' => '1', '--offline' => true];

        $lock->acquire();
        try {
            $reset->setInputs([self::OLD, 'RESET 1 first']);
            self::assertSame(0, $reset->execute($arguments));
            self::assertSame(1, preg_match('/\b[a-f0-9]{32}\b/', $reset->getDisplay(), $matches));
            $operationId = $matches[0];
            $marker = $recovery->resetMarker(1);
            self::assertNotNull($marker);
            $receipt = $pdo->query('SELECT id, description FROM EventLog')->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($receipt);

            self::assertTrue($recovery->resetByAdministrator(1, 2, 'second', '127.0.0.1', $recovery->sessionGeneration(1)));
            $pdo->exec("INSERT INTO EventLog (date, ipAddress, action, level) VALUES (0, '', 'ordinary.event', 'INFO')");
            $invalid = $pdo->prepare("INSERT INTO EventLog (date, ipAddress, action, level, description)
                VALUES (0, '', 'totp.reset', 'INFO', ?)");
            $lookalike = json_decode($receipt['description'], true, flags: JSON_THROW_ON_ERROR);
            $lookalike['operationId'] = str_repeat('a', 32);
            $invalid->execute([null]);
            $invalid->execute(['{']);
            foreach ([
                ['reason' => 'other_reason'],
                ['authorization' => ['master_password']],
                ['result' => 'RESET_PENDING'],
                ['targetUserId' => '1'],
                ['targetUserId' => 65536],
                ['caseRevision' => str_repeat('A', 32)],
                ['operationId' => str_repeat('a', 31) . "\n"],
            ] as $changes) {
                $invalid->execute([json_encode($changes + $lookalike, JSON_THROW_ON_ERROR)]);
            }

            self::assertTrue($eventlog->clear());
            self::assertSame([$receipt['id']], $pdo->query('SELECT id FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

            $reset->setInputs([self::OLD]);
            self::assertSame(0, $reset->execute($arguments + ['--operation' => $operationId]));
            $reset->setInputs([self::OLD]);
            self::assertSame(1, $reset->execute(['userId' => '2', '--offline' => true, '--operation' => $operationId]));
            self::assertSame($marker, $recovery->resetMarker(1));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
        } finally {
            $lock->release();
        }
    }

    /** @return array{PDO, MasterPasswordRequestLock, TotpRecoveryStorage} */
    private function offlineResetFixture(): array
    {
        $pdo = $this->restoreDatabaseWithUsers();
        $insertConfig = $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?)');
        $insertConfig->execute(['masterPwd', Hash::hashMasterKey(self::OLD)]);
        $config = (new ConfigData())->setDbHost((string)getenv('DB_SERVER'))
            ->setDbName($pdo->query('SELECT DATABASE()')->fetchColumn())
            ->setDbUser('root')->setDbPass((string)getenv('DB_PASS'))->setInstalled(true);
        $lock = new MasterPasswordRequestLock($config, new PDOWrapper());
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn(self::OLD);
        $enrollments = new TotpEnrollmentStorage($this->storage($pdo), $keys, $lock, new Crypt());
        $lock->acquire();
        try {
            $pdo->exec('UPDATE User SET isAdminApp = 1 WHERE id = 1');
            $enrollments->create(new TotpEnrollment(1, true, 'active synthetic seed'));
            $enrollments->create(new TotpEnrollment(2, false, 'inactive synthetic seed'));
        } finally {
            $lock->release();
        }

        return [$pdo, $lock, $this->recovery($pdo, $lock, $enrollments)];
    }

    #[Test]
    #[RunInSeparateProcess]
    #[TestWith([false])]
    #[TestWith([true])]
    public function webDisableRevokesSessionsAndAllowsPrimaryOnlySignIn(bool $administrator): void
    {
        [, $dependencies, $seeds] = $this->webTotpFixture();
        [$pendingId, $authenticatedId] = $this->authenticateBeforeRestore($dependencies, $seeds[1]);
        if ($administrator) {
            session_id('');
            [, $actorId] = $this->authenticateBeforeRestore($dependencies, $seeds[2], 'second');
            session_id($actorId);
        }
        [, $options] = $this->restoreWebRequest($dependencies, 'login/recovery');
        $data = json_decode((string)$options->body(), true, flags: JSON_THROW_ON_ERROR)['data'];
        [$actor, $response] = $this->restoreWebRequest($dependencies, 'login/recovery', [
            'action' => $administrator ? 'disable-user' : 'disable',
            'csrf' => $data['csrf'],
            'confirmDisable' => 'yes',
            'targetId' => '1',
            'verifiedLogin' => 'first',
        ]);
        self::assertTrue(json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR)['data']['authenticatorDisabled'] ?? false, (string)$response->body());
        self::assertSame($administrator, $actor->getAuthCompleted());
        foreach ([$pendingId => 'login/challenge', $authenticatedId => 'login/recovery'] as $oldId => $route) {
            session_id($oldId);
            [$stale, $response] = $this->restoreWebRequest($dependencies, $route);
            self::assertSame(403, (int)$response->code());
            self::assertFalse($stale->getAuthCompleted());
            self::assertNull($stale->getPendingLogin());
        }
        session_id('');
        [$signedIn] = $this->restoreWebRequest($dependencies, 'login/login', []);
        self::assertTrue($signedIn->getAuthCompleted());
        self::assertNull($signedIn->getPendingLogin());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function disabledUserCannotResumePendingOrCompletedWebSessions(bool $alreadyDisabled, bool $reenable): void
    {
        [$pdo, $dependencies, $seeds] = $this->webTotpFixture();
        [$pendingId, $authenticatedId] = $this->authenticateBeforeRestore($dependencies, $seeds[1]);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM TotpWebSessionGeneration WHERE userId = 1')->fetchColumn());

        $users = new UserRepository(
            $dependencies[DatabaseInterface::class],
            $this->context,
            self::createStub(EventDispatcherInterface::class),
            new QueryFactory('mysql'),
        );
        $user = $users->getById(1)->getData(UserModel::class);
        self::assertInstanceOf(UserModel::class, $user);
        if ($alreadyDisabled) {
            // Model a disabled User carried over from before generation rotation was introduced.
            $pdo->exec('UPDATE User SET isDisabled = 1 WHERE id = 1');
        } else {
            $users->update($user->mutate(['isDisabled' => true]), actorId: 2);
        }
        if ($reenable) {
            $users->update($user);
        }

        foreach ([$pendingId => 'login/challenge', $authenticatedId => 'login/recovery'] as $oldId => $route) {
            session_id($oldId);
            [$stale, $response] = $this->restoreWebRequest($dependencies, $route);
            self::assertSame(403, (int) $response->code());
            self::assertFalse($stale->getAuthCompleted());
            self::assertNull($stale->getPendingLogin());
            self::assertNull($stale->getVault());
        }
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM TotpEnrollment')->fetchColumn());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function enablingMandatoryPolicyThroughWebInvalidatesIndependentSessions(bool $maintenance, bool $saveFails): void
    {
        [$pdo, $dependencies, $seeds, $config] = $this->webTotpFixture();
        [$pendingId, $authenticatedId] = $this->authenticateBeforeRestore($dependencies, $seeds[1]);

        session_id('');
        [, $administratorId] = $this->authenticateBeforeRestore($dependencies, $seeds[2], 'second');
        session_id($administratorId);
        [$administrator] = $this->restoreWebRequest($dependencies, 'login/recovery');
        self::assertTrue($administrator->getAuthCompleted());
        self::assertNotNull($administrator->getCSRF());
        self::assertNull($administrator->getTotpPolicySessionGeneration());
        $headers = [
            'HTTP_X_CSRF' => $administrator->getCSRF(),
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ];
        $form = [
            'site_lang' => 'en_US',
            'totp_policy_present' => '1',
            'totp_mandatory_enabled' => 'on',
        ];
        $xmlPath = $this->restoreSessionRoot . '/config.xml';
        $cachePath = $this->restoreSessionRoot . '/config.cache';
        $lockPath = $this->restoreSessionRoot . '/maintenance.lock';
        $appLock = new AppLock($lockPath, new FileHandlerFactory());
        $dependencies[AppLockHandler::class] = $appLock;
        try {
            if ($maintenance) {
                $config->setMaintenance(true);
                $config->setSiteLang('en_US');
                $config->setSiteTheme('material-blue');
                $configFile = new ConfigFile(
                    new XmlFileStorage(new FileHandler($xmlPath, 'w+')),
                    new FileCache($cachePath),
                    $this->context,
                    $config,
                );
                $configFile->save($config);
                $dependencies[ConfigFileService::class] = $configFile;
                $appLock->lock(2, 'config');
                [, $denied] = $this->dispatchRestoreWebRequest(
                    $dependencies, 'configGeneral/save', $form + ['maintenance_enabled' => 'on'], $headers,
                );
                $deniedBody = json_decode((string)$denied->body(), true, flags: JSON_THROW_ON_ERROR);
                self::assertStringContainsString('Disable maintenance mode', $deniedBody['description']);
                self::assertSame(0, (int)$pdo->query('SELECT mandatory FROM TotpPolicy WHERE id = 1')->fetchColumn());
                self::assertSame(2, $appLock->getLock());
            }
            if ($saveFails) {
                $failingConfig = self::createStub(ConfigFileService::class);
                $failingConfig->method('getConfigData')->willReturn($config);
                $failingConfig->method('save')->willThrowException(new \RuntimeException('Synthetic configuration write failure'));
                $dependencies[ConfigFileService::class] = $failingConfig;
            }
            [$actingSession, $response] = $this->dispatchRestoreWebRequest($dependencies, 'configGeneral/save', $form, $headers);
            self::assertSame($saveFails ? 2 : false, $appLock->getLock());
            if ($maintenance) {
                self::assertFileExists($cachePath);
                $xml = $this->readConfigFixture($xmlPath, $cachePath);
                self::assertSame($saveFails, $xml->getConfigData()->isMaintenance());
                if ($saveFails) {
                    $storedConfig = (string)file_get_contents($xmlPath);
                    self::assertStringContainsString('<maintenance>1</maintenance>', $storedConfig);
                    file_put_contents($xmlPath, str_replace('<maintenance>1</maintenance>', '<maintenance>0</maintenance>', $storedConfig));
                    unlink($lockPath);
                    unlink($cachePath);
                }
                $reloadedConfig = $this->readConfigFixture($xmlPath, $cachePath);
                self::assertFalse($reloadedConfig->getConfigData()->isMaintenance());
                self::assertFalse($appLock->getLock());
                self::assertFileExists($cachePath);
                $dependencies[ConfigFileService::class] = $reloadedConfig;
            }
        } finally {
            $appLock->unlock();
        }

        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        if ($saveFails) {
            self::assertSame('ERROR', $body['status']);
            self::assertTrue($body['data']['policyCommitted']);
            self::assertTrue($body['data']['maintenanceExitFailed']);
        } else {
            self::assertSame('index.php?r=login/index', $body['data']['url'] ?? null, (string)$response->body());
        }
        self::assertFalse($actingSession->getAuthCompleted());
        $policy = $pdo->query('SELECT mandatory, sessionGeneration FROM TotpPolicy WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($policy);
        self::assertSame(1, (int)$policy['mandatory']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $policy['sessionGeneration']);
        self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.policy'")->fetchColumn());

        foreach ([$pendingId => 'login/challenge', $authenticatedId => 'login/recovery'] as $oldId => $route) {
            session_id($oldId);
            [$stale, $response] = $this->restoreWebRequest($dependencies, $route);
            self::assertSame(403, (int)$response->code());
            self::assertFalse($stale->getAuthCompleted());
            self::assertNull($stale->getPendingLogin());
        }

        session_id('');
        [$fresh, $response] = $this->restoreWebRequest($dependencies, 'login/login', []);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('index.php?r=login/challenge', $body['data']['url'] ?? null, (string)$response->body());
        self::assertSame($policy['sessionGeneration'], $fresh->getTotpPolicySessionGeneration());

        if ($saveFails) {
            session_id('');
            [, $recoveredAdministratorId] = $this->authenticateBeforeRestore($dependencies, $seeds[2], 'second', stepOffset: 1);
            session_id($recoveredAdministratorId);
            $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
            [, $configuration] = $this->restoreWebRequest($dependencies, 'configManager/index');
            $view = new Crawler((string)$configuration->body());
            self::assertCount(1, $view->filterXPath('//input[@id="totp_mandatory_enabled" and @checked]'));
            self::assertCount(1, $view->filterXPath('//input[@id="maintenance_enabled" and not(@checked)]'));
        }

        if (!$maintenance) {
            // The provider must encounter a user who would qualify for primary-only login under optional policy.
            $pdo->exec('DELETE FROM TotpEnrollment WHERE userId = 1');
            self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM TotpEnrollment WHERE userId = 1')->fetchColumn());
            self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM TotpWebState WHERE userId = 1 AND resetMarker IS NOT NULL')->fetchColumn());
            $ldapData = (new LdapAuthData(true))->success();
            $ldapData->setName('Synthetic directory user');
            $ldapData->setEmail('directory@example.test');
            $ldap = self::createStub(LdapAuthService::class);
            $ldap->method('authenticate')->willReturn($ldapData);
            $dependencies[LdapAuthService::class] = $ldap;
            $config->setLdapEnabled(true);
            $config->setLdapDefaultGroup(1);
            $config->setLdapDefaultProfile(1);
            session_id('');
            [$ldapSession, $response] = $this->restoreWebRequest($dependencies, 'login/login', []);
            $this->assertMandatoryProviderEnrollment($ldapSession, $response, AuthType::Ldap, $policy['sessionGeneration']);

            $config->setLdapEnabled(false);
            $config->setAuthBasicEnabled(true);
            $config->setAuthBasicAutoLoginEnabled(true);
            session_id('');
            [$basicSession, $response] = $this->dispatchRestoreWebRequest(
                $dependencies,
                'login/login',
                ['user' => '', 'pass' => ''],
                ['PHP_AUTH_USER' => 'first', 'REMOTE_USER' => 'first', 'PHP_AUTH_PW' => self::ADMIN_PASSWORD],
            );
            $this->assertMandatoryProviderEnrollment($basicSession, $response, AuthType::Browser, $policy['sessionGeneration']);
        }
    }

    private function readConfigFixture(string $xmlPath, string $cachePath): ConfigFile
    {
        return new ConfigFile(new XmlFileStorage(new FileHandler($xmlPath, 'r+')), new FileCache($cachePath), $this->context);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[TestWith([true])]
    #[TestWith([false])]
    public function mandatoryPolicyAndAuthenticatorDisableSerializeInBothOrders(bool $enableFirst): void
    {
        [$pdo, $dependencies, $seeds] = $this->webTotpFixture();
        [, $authenticatedId] = $this->authenticateBeforeRestore($dependencies, $seeds[1]);
        [$authenticated] = $this->restoreWebRequest($dependencies, 'login/recovery');
        $proof = $authenticated->getTotpRecoveryProof();
        self::assertNotNull($proof);
        $verifier = $pdo->query('SELECT pass FROM User WHERE id = 1')->fetchColumn();
        self::assertIsString($verifier);
        self::assertTrue($proof->matchesCredential($verifier));
        $disableInput = json_encode([
            $proof->version->enrollmentGeneration,
            $proof->version->setGeneration,
            TotpMutationProof::credentialRevision($verifier),
        ], JSON_THROW_ON_ERROR) . "\n";

        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $barrier = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $database, 'root', getenv('DB_PASS') ?: '');
        $barrier->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $barrier->beginTransaction();
        try {
            $barrier->query('SELECT id FROM EventLog WHERE id >= 1 FOR UPDATE')->closeCursor();
            $this->withMutationWorker($pdo, function ($input, int $threadId) use ($pdo, $barrier, $enableFirst, $disableInput): void {
                fwrite($input, $enableFirst ? "start\n" : $disableInput);
                $this->awaitLockingRead($pdo, $threadId, 'INSERT INTO EventLog%');

                $this->withMutationWorker($pdo, function ($queuedInput, int $queuedThread) use ($pdo, $barrier, $enableFirst, $disableInput): void {
                    fwrite($queuedInput, $enableFirst ? $disableInput : "start\n");
                    try {
                        $this->awaitLockingRead(
                            $pdo, $queuedThread, 'SELECT mandatory, sessionGeneration FROM TotpPolicy WHERE id = 1 FOR UPDATE',
                        );
                    } finally {
                        $barrier->rollBack();
                    }
                }, mode: $enableFirst ? 'disable-for-policy-race' : 'enable-policy', expected: $enableFirst ? 'denied' : 'committed');
            }, mode: $enableFirst ? 'enable-policy' : 'disable-for-policy-race', expected: 'committed');
        } finally {
            if ($barrier->inTransaction()) {
                $barrier->rollBack();
            }
        }

        $actions = $pdo->query("SELECT action FROM EventLog WHERE action IN ('totp.disable', 'totp.policy') ORDER BY id")
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame($enableFirst ? ['totp.policy'] : ['totp.disable', 'totp.policy'], $actions);
        self::assertSame((int)$enableFirst, (int)$pdo->query('SELECT COUNT(*) FROM TotpEnrollment WHERE userId = 1')->fetchColumn());
        $generation = $pdo->query('SELECT sessionGeneration FROM TotpPolicy WHERE id = 1 AND mandatory = 1')->fetchColumn();
        self::assertIsString($generation);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $generation);

        session_id($authenticatedId);
        [$stale, $response] = $this->restoreWebRequest($dependencies, 'login/recovery');
        self::assertSame(403, (int)$response->code());
        self::assertFalse($stale->getAuthCompleted());

        session_id('');
        [$fresh, $response] = $this->restoreWebRequest($dependencies, 'login/login', []);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        $step = $enableFirst ? PendingLoginStep::Challenge : PendingLoginStep::Enrollment;
        $url = $enableFirst ? 'index.php?r=login/challenge' : 'index.php?r=login/enrollment';
        self::assertSame($url, $body['data']['url'] ?? null, (string)$response->body());
        self::assertSame($step, $fresh->getPendingLogin()?->step);
        self::assertSame($generation, $fresh->getTotpPolicySessionGeneration());
        self::assertFalse($fresh->getAuthCompleted());
    }

    private function assertMandatoryProviderEnrollment(Session $session, Response $response, AuthType $provider, string $generation): void
    {
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('index.php?r=login/enrollment', $body['data']['url'] ?? null, (string)$response->body());
        self::assertSame($provider, $session->getPendingLogin()?->provider);
        self::assertSame(PendingLoginStep::Enrollment, $session->getPendingLogin()?->step);
        self::assertFalse($session->getAuthCompleted());
        self::assertSame($generation, $session->getTotpPolicySessionGeneration());
    }

    /** @return array{PDO, array, array<int, string>, ConfigData} */
    private function webTotpFixture(): array
    {
        $pdo = $this->restoreDatabaseWithUsers();
        $config = new ConfigData();
        $config->setDbName($pdo->query('SELECT DATABASE()')->fetchColumn());
        $config->setDbHost((string)getenv('DB_SERVER'));
        $config->setDbUser('root');
        $config->setDbPass((string)getenv('DB_PASS'));
        $config->setInstalled(true);
        $config->setAuthBasicEnabled(false);
        $config->setPasswordSalt($this->passwordSalt);
        $config->setDatabaseVersion(Version::getVersionStringNormalized());
        $config->setConfigVersion(Version::getVersionStringNormalized());
        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $configFile->method('save')->willReturnSelf();
        $storage = $this->storage($pdo);
        $events = $this->createStub(EventDispatcherInterface::class);
        $lock = new MasterPasswordRequestLock($config, new PDOWrapper());
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn(self::OLD);
        $crypt = new Crypt();
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, $crypt);
        $insertConfig = $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?)');
        $insertConfig->execute(['masterPwd', Hash::hashMasterKey(self::OLD)]);
        $insertConfig->execute(['masterPasswordActivityLock', '1']);
        $insertConfig->execute(['lastupdatempass', '1']);
        $seeds = [1 => 'first synthetic seed', 2 => 'second synthetic seed'];
        $lock->acquire();
        try {
            foreach ([1 => 'first', 2 => 'second'] as $id => $login) {
                $wrappingPassword = self::ADMIN_PASSWORD . $login . $this->passwordSalt;
                $wrappingKey = $crypt->makeSecuredKey($wrappingPassword);
                $pdo->prepare('UPDATE User SET pass = ?, mPass = ?, mKey = ?, lastUpdateMPass = 1, isAdminApp = ? WHERE id = ?')
                    ->execute([Hash::hashKey(self::ADMIN_PASSWORD), $crypt->encrypt(self::OLD, $wrappingKey, $wrappingPassword), $wrappingKey, $id === 2 ? 1 : 0, $id]);
                $enrollments->create(new TotpEnrollment($id, true, $seeds[$id]));
            }
        } finally {
            $lock->release();
        }

        $dependencies = [
            ConfigFileService::class => $configFile,
            DatabaseInterface::class => new Database($storage, $events),
            DbStorageHandler::class => $storage,
            RequestLockPort::class => $lock,
            SessionHandlerInterface::class => null,
            SessionLifecycleHandler::class => new SessionLifecycleHandler(
                function (string $name, string $value): bool {
                    $this->restoreCompletionCookies[session_id()] = $value;
                    return true;
                }
            ),
            'webTotpRecoveryEnabled' => true,
            \SP\Domain\Totp\Ports\WebTotpRecoveryRepository::class => \DI\get(TotpRecoveryStorage::class),
            \SP\Domain\Totp\Ports\TotpPolicyRepository::class => \DI\get(TotpRecoveryStorage::class),
            'sessionTotpHandoff' => \DI\autowire(LocalTotpChallenge::class)
                ->constructorParameter('store', null)->constructorParameter('ldap', null),
        ];
        $this->restoreSessionRoot = sys_get_temp_dir() . '/sp-totp-web-' . bin2hex(random_bytes(8));
        mkdir($this->restoreSessionRoot . '/before', 0700, true);
        mkdir($this->restoreSessionRoot . '/after', 0700);
        session_save_path($this->restoreSessionRoot . '/before');

        return [$pdo, $dependencies, $seeds, $config];
    }

    private function restoreDatabaseWithUsers(): PDO
    {
        $pdo = $this->isolatedDatabase();
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $schemaFile = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/dbstructure.sql');
        foreach ($schemaFile->parse() as $statement) {
            $pdo->exec($statement);
        }
        $pdo->exec("INSERT INTO UserGroup (id, name) VALUES (1, 'synthetic')");
        $pdo->exec("INSERT INTO UserProfile (id, name, profile) VALUES (1, 'synthetic', '{}')");
        $pdo->exec("INSERT INTO User (id, name, userGroupId, login, pass, userProfileId, hashSalt) VALUES
            (1, 'first', 1, 'first', 'synthetic hash', 1, 'synthetic salt'),
            (2, 'second', 1, 'second', 'synthetic hash', 1, 'synthetic salt')");

        return $pdo;
    }

    #[Test]
    #[RunInSeparateProcess]
    public function offlineRevocationClearsCodesRevivedByRestoringOneBackupSnapshot(): void
    {
        $pdo = $this->restoreDatabaseWithUsers();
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
        $recovery = new TotpRecoveryStorage($storage, $requestLock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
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
        $pdo->exec("UPDATE User SET isAdminApp = 1 WHERE id = 1");
        $previousGeneration = bin2hex(str_repeat("\r\f", 8));
        $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (2, ?)')->execute([$previousGeneration]);
        $crypt = new Crypt();
        $wrappingPassword = self::ADMIN_PASSWORD . 'first' . $this->passwordSalt;
        $wrappingKey = $crypt->makeSecuredKey($wrappingPassword);
        $pdo->prepare('UPDATE User SET pass = ?, mPass = ?, mKey = ?, lastUpdateMPass = 1 WHERE id = 1')
            ->execute([Hash::hashKey(self::ADMIN_PASSWORD), $crypt->encrypt(self::OLD, $wrappingKey, $wrappingPassword), $wrappingKey]);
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
        $config->setAuthBasicEnabled(false);
        $config->setPasswordSalt($this->passwordSalt);
        $config->setDatabaseVersion(Version::getVersionStringNormalized());
        $config->setConfigVersion(Version::getVersionStringNormalized());
        $writer = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $config->getDbName(), 'root', getenv('DB_PASS') ?: '');
        $writer->exec('SET innodb_lock_wait_timeout = 1');
        $competing = new TotpRecoveryStorage($this->storage($writer), $requestLock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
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
        self::assertStringContainsString('CREATE TABLE `TotpWebSessionGeneration`', $sql);
        self::assertStringNotContainsString($codes[1], $sql);
        $lock = new MasterPasswordRequestLock($config, new PDOWrapper());
        $webDependencies = [
            ConfigFileService::class => $configFile,
            DatabaseInterface::class => $database,
            DbStorageHandler::class => $storage,
            RequestLockPort::class => $lock,
            SessionHandlerInterface::class => null,
            SessionLifecycleHandler::class => new SessionLifecycleHandler(
                function (string $name, string $value): bool {
                    self::assertSame(SessionLifecycleHandler::completionCookieName(), $name);
                    $this->restoreCompletionCookies[session_id()] = $value;

                    return true;
                }
            ),
            \SP\Domain\Totp\Ports\WebTotpRecoveryRepository::class => \DI\get(TotpRecoveryStorage::class),
            \SP\Domain\Totp\Ports\TotpPolicyRepository::class => \DI\get(TotpRecoveryStorage::class),
            'webTotpRecoveryEnabled' => true,
        ];
        $optionThree = is_dir(UatPendingKeyStore::DIRECTORY);
        $handoff = \DI\autowire(LocalTotpChallenge::class)->constructorParameter('ldap', null)->constructorParameter(
            'cookieWriter',
            new \DI\Definition\ValueDefinition(
                function (string $name, #[\SensitiveParameter] string $value): bool {
                    self::assertSame(LocalTotpChallenge::cookieName(), $name);
                    if ($value === '') {
                        unset($this->restorePendingCookies[session_id()]);
                    } else {
                        $this->restorePendingCookies[session_id()] = $value;
                    }

                    return true;
                }
            )
        );
        if ($optionThree) {
            $webDependencies['uatLocalTotpChallenge'] = \DI\get(LocalTotpChallenge::class);
            $webDependencies[LocalTotpChallenge::class] = $handoff;
        } else {
            $webDependencies['sessionTotpHandoff'] = $handoff->constructorParameter('store', null);
        }
        $this->restoreSessionRoot = sys_get_temp_dir() . '/sp-totp-sessions-' . bin2hex(random_bytes(8));
        mkdir($this->restoreSessionRoot . '/before', 0700, true);
        mkdir($this->restoreSessionRoot . '/after', 0700);
        session_save_path($this->restoreSessionRoot . '/before');
        $oldSessionIds = $this->authenticateBeforeRestore($webDependencies, $first->seed);
        $this->restoreIngress = new RestoreIngress($this->restoreSessionRoot . '/ingress');
        $this->assertIngressClosed(false);
        $this->assertIngressClosed(true);
        if ($optionThree) {
            $store = new UatPendingKeyStore($crypt);
            $claims = glob(UatPendingKeyStore::DIRECTORY . '/*.claim');
            self::assertCount(1, $claims);
            $store->cancel(pathinfo($claims[0], PATHINFO_FILENAME));
            self::assertSame([], glob(UatPendingKeyStore::DIRECTORY . '/*.claim'));
            self::assertSame([], glob(UatPendingKeyStore::DIRECTORY . '/*.payload'));
        }
        // Model the operator switching all workers to a clean backend before importing.
        session_id('');
        session_save_path($this->restoreSessionRoot . '/after');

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
        self::assertSame($previousGeneration, $recovery->sessionGeneration(2));
        self::assertEquals($first, $enrollments->find(1));
        self::assertEquals($second, $enrollments->find(2));
        self::assertEquals($version, $recovery->currentVersion(1));
        self::assertFalse($recovery->consume($version, $codes[0]));
        self::assertTrue($recovery->consume($version, $codes[1]));
        self::assertTrue($recovery->consume($version, $codes[2]));

        // Import again so revocation receives the same unmodified snapshot.
        $restore();
        $restoredRecovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $validatedEnrollments, $this->preparedSql);
        $tester = new CommandTester(new RevokeRestoredCodesCommand($validatedKeys, $restoredRecovery, new NullLogger(), $configFile));
        $lock->acquire();
        try {
            $tester->setInputs([self::NEW]);
            self::assertSame(1, $tester->execute(['--offline' => true]));
            self::assertSame(19, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
            self::assertFalse($restoredRecovery->restoredCodesAreRevoked());
            $reset = new CommandTester(new ResetLastAdministratorCommand(
                $validatedKeys, $restoredRecovery, new ResetTotpOfflineUseCase($restoredRecovery), new NullLogger(), $configFile
            ));
            $reset->setInputs([self::OLD, 'RESET 1 first']);
            self::assertSame(1, $reset->execute(['userId' => '1', '--offline' => true]));
            self::assertNull($restoredRecovery->resetMarker(1));

            $this->interruptRevocationProcess($pdo, $writer);
            self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoverySet')->fetchColumn());
            self::assertSame(19, (int)$pdo->query('SELECT COUNT(*) FROM TotpRecoveryVerifier')->fetchColumn());
            $this->assertIngressClosed(false);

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

        $lock->acquire();
        try {
            $arguments = ['userId' => '1', '--offline' => true];
            $validatedKeys->set(self::OLD);
            $case = $restoredRecovery->inspectOfflineReset(1);
            self::assertNotNull($case);
            $competingStorage = $this->storage($writer);
            $competingRecovery = new TotpRecoveryStorage($competingStorage, $lock, new HashServiceAdapter(), $validatedEnrollments, $this->preparedSql);
            $versionDuringConfirmation = $competingRecovery->currentVersion(1);
            self::assertNotNull($versionDuringConfirmation);
            self::assertNotNull($competingRecovery->regenerate(...self::mutation($versionDuringConfirmation)));
            self::assertFalse($restoredRecovery->resetLastAdministrator($case, null, null));
            $restoredRecovery->revokeRestoredCodes();
            self::assertTrue($restoredRecovery->restoredCodesAreRevoked());
            $competingRotation = $this->masterPasswordRotation(
                $competingStorage, $lock, $validatedEnrollments, $this->createStub(AccountMasterPasswordService::class)
            );
            $this->assertRejected(
                static fn() => $competingRotation->changeMasterPassword(new UpdateMasterPassRequest(self::OLD, self::NEW, $oldHash)),
                'Master password activity is busy'
            );
            self::assertFalse($writer->inTransaction());
            $case = $restoredRecovery->inspectOfflineReset(1);
            self::assertNotNull($case);
            $pdo->exec("UPDATE User SET name = 'changed identity' WHERE id = 1");
            self::assertFalse($restoredRecovery->resetLastAdministrator($case, null, null));
            $pdo->exec("UPDATE User SET name = 'first' WHERE id = 1");
            $case = $restoredRecovery->inspectOfflineReset(1);
            self::assertNotNull($case);
            [$payload, $protectedKey] = $validatedEnrollments->encode(new TotpEnrollment(1, true, 'changed enrollment seed'));
            $updateEnrollment = $pdo->prepare('UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = 1');
            $updateEnrollment->execute([$payload, $protectedKey]);
            self::assertFalse($restoredRecovery->resetLastAdministrator($case, null, null));
            $updateEnrollment->execute([$before[0]['payload'], $before[0]['protectedKey']]);
            self::assertNull($restoredRecovery->resetMarker(1));
            self::assertFalse($restoredRecovery->offlineResetWasCommitted(1, $case->operationId));
            $validatedKeys->clear();
        } finally {
            $lock->release();
        }

        // The operator tries restricted sign-in before falling back to the CLI.
        $this->restoreIngress->setPhase('restricted');
        $this->assertIngressClosed(false);
        session_id('');
        [$challenge] = $this->restoreWebRequest($webDependencies, 'login/login', []);
        self::assertNotNull($challenge->getPendingLogin());
        [$denied, $response] = $this->restoreWebRequest($webDependencies, 'login/challenge', [
            'action' => 'authenticator',
            'csrf' => $challenge->getCSRF(),
            'verificationCode' => 'invalid',
        ]);
        self::assertSame('ERROR', json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertFalse($denied->getAuthCompleted());
        $this->restoreIngress->setPhase('closed');
        $this->assertIngressClosed(true);
        self::assertCount(1, $this->rows($pdo, 'TotpRecoverySet'));
        self::assertSame([], $this->rows($pdo, 'TotpRecoveryVerifier'));

        $lock->acquire();
        try {
            $tester->setInputs([self::OLD]);
            self::assertSame(1, $tester->execute(['--offline' => true, '--verify-only' => true]));
            $reset->setInputs([self::NEW]);
            self::assertSame(1, $reset->execute($arguments));
            $reset->setInputs([self::OLD, 'RESET 2 second']);
            self::assertSame(1, $reset->execute($arguments));
            self::assertNull($restoredRecovery->resetMarker(1));
            $reset->setInputs([self::OLD]);
            self::assertSame(1, $reset->execute(['userId' => '2', '--offline' => true]));

            $pdo->exec("CREATE TRIGGER reject_offline_audit BEFORE INSERT ON EventLog
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic audit failure'");
            $reset->setInputs([self::OLD, 'RESET 1 first']);
            self::assertSame(1, $reset->execute($arguments));
            self::assertEquals($first, $enrollments->find(1));
            self::assertNull($restoredRecovery->resetMarker(1));
            self::assertCount(1, $this->rows($pdo, 'TotpRecoverySet'));
            $pdo->exec('DROP TRIGGER reject_offline_audit');

            $usersBeforeReset = $pdo->query('SELECT * FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $reset->setInputs([self::OLD, 'RESET 1 first']);
            self::assertSame(0, $reset->execute($arguments));
            self::assertSame($usersBeforeReset, $pdo->query('SELECT * FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
            self::assertSame('mandatory', $pdo->query("SELECT value FROM Config WHERE parameter = 'syntheticSitePolicy'")->fetchColumn());
            self::assertNull($enrollments->find(1));
            $marker = $restoredRecovery->resetMarker(1);
            self::assertNotNull($marker);
            $audit = $pdo->query("SELECT userId, login, description FROM EventLog WHERE action = 'totp.reset'")->fetch(PDO::FETCH_ASSOC);
            self::assertNull($audit['userId']);
            self::assertNull($audit['login']);
            $details = json_decode($audit['description'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('master_password', $details['authorization']);
            self::assertTrue($restoredRecovery->restoredCodesAreRevoked());
            self::assertStringNotContainsString(self::OLD, $reset->getDisplay());
            $operation = $arguments + ['--operation' => $details['operationId']];
            self::assertStringContainsString($details['operationId'], $reset->getDisplay());
            self::assertStringContainsString($details['caseRevision'], $reset->getDisplay());
            $reset->setInputs([self::NEW]);
            self::assertSame(1, $reset->execute($operation));
            $reset->setInputs([self::OLD]);
            self::assertSame(0, $reset->execute($operation));
            $reset->setInputs([self::OLD]);
            self::assertSame(1, $reset->execute(['userId' => '2', '--offline' => true, '--operation' => $details['operationId']]));
            self::assertSame($marker, $restoredRecovery->resetMarker(1));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
        } finally {
            $lock->release();
        }
        $this->restoreIngress->setPhase('restricted');
        $this->assertIngressClosed(false);
        $this->verifyRestoredWebAdministrator($webDependencies, $oldSessionIds, $restoredRecovery, $enrollments);
        $authenticatedId = session_id();
        $lock->acquire();
        try {
            $enrolled = $enrollments->find(1);
            $reset->setInputs([self::OLD]);
            self::assertSame(0, $reset->execute($operation));
            self::assertEquals($enrolled, $enrollments->find(1));
            self::assertNull($restoredRecovery->resetMarker(1));
            self::assertSame(2, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.reset'")->fetchColumn());
        } finally {
            $lock->release();
        }
        $this->restoreIngress->setPhase('open');
        session_id('');
        $general = $this->restoreIngress->request(
            'login/login', [], false, fn(string $route, ?array $form) => $this->dispatchRestoreWebRequest($webDependencies, $route, $form)
        );
        self::assertIsArray($general);
        self::assertNotNull($general[0]->getPendingLogin());
        $pendingId = session_id();

        // Exercise a Web reset after reopening against the administrator's existing sessions.
        $pdo->exec('UPDATE User SET isDisabled = 0, isAdminApp = 1 WHERE id = 2');
        $lock->acquire();
        try {
            self::assertTrue($restoredRecovery->resetByAdministrator(2, 1, 'first', '127.0.0.1', $restoredRecovery->sessionGeneration(2)));
        } finally {
            $lock->release();
        }
        foreach ([$authenticatedId => 'login/recovery', $pendingId => 'login/challenge'] as $staleId => $route) {
            session_id($staleId);
            [$stale, $response] = $this->restoreWebRequest($webDependencies, $route);
            self::assertSame(403, (int)$response->code());
            self::assertFalse($stale->getAuthCompleted());
            self::assertNull($stale->getPendingLogin());
            self::assertNull($stale->getVault());
        }
    }

    /** @return array{string, string} */
    private function authenticateBeforeRestore(array $dependencies, string $seed, string $login = 'first', int $stepOffset = 0): array
    {
        [$pending, $response] = $this->restoreWebRequest($dependencies, 'login/login', ['user' => $login]);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('index.php?r=login/challenge', $body['data']['url'] ?? null, (string)$response->body());
        self::assertNotNull($pending->getPendingLogin());
        if (is_dir(UatPendingKeyStore::DIRECTORY)) {
            self::assertNotNull($pending->getPendingKeyHandle());
        }
        $pendingId = session_id();

        session_id('');
        [$challenge] = $this->restoreWebRequest($dependencies, 'login/login', ['user' => $login]);
        if (is_dir(UatPendingKeyStore::DIRECTORY)) {
            self::assertNotNull($challenge->getPendingKeyHandle());
        }
        [$authenticated] = $this->restoreWebRequest($dependencies, 'login/challenge', [
            'user' => $login,
            'action' => 'authenticator',
            'csrf' => $challenge->getCSRF(),
            'verificationCode' => self::authenticatorCode($seed, $stepOffset),
        ]);
        self::assertTrue($authenticated->getAuthCompleted());
        self::assertTrue($authenticated->isLoggedIn());
        self::assertNotNull($authenticated->getTotpRecoveryProof());

        return [$pendingId, session_id()];
    }

    private function verifyRestoredWebAdministrator(
        array $dependencies,
        array $oldSessionIds,
        TotpRecoveryStorage $recovery,
        TotpEnrollmentStorage $enrollments
    ): void {
        $generation = $recovery->sessionGeneration(1);
        self::assertNotNull($generation);
        foreach ($oldSessionIds as $oldId) {
            session_id($oldId);
            [$replayed] = $this->restoreWebRequest($dependencies, 'login/recovery');
            self::assertFalse($replayed->isLoggedIn());
            self::assertFalse($replayed->getAuthCompleted());
            self::assertNull($replayed->getPendingLogin());
            self::assertNull($replayed->getTotpRecoveryProof());
            self::assertNotSame($oldId, session_id());
        }

        session_id('');
        [$pending, $response] = $this->restoreWebRequest($dependencies, 'login/login', []);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('index.php?r=login/enrollment', $body['data']['url'] ?? null, (string)$response->body());
        self::assertFalse($pending->getAuthCompleted());
        if (is_dir(UatPendingKeyStore::DIRECTORY)) {
            self::assertNotNull($pending->getPendingKeyHandle());
        }
        $pendingId = session_id();
        $token = $pending->getCSRF();
        [$staged, $response] = $this->restoreWebRequest($dependencies, 'login/enrollment', [
            'action' => 'start',
            'csrf' => $token,
        ]);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $body['status'], (string)$response->body());
        self::assertFalse($staged->getAuthCompleted());
        self::assertNotNull($recovery->resetMarker(1));
        $this->assertIngressClosed(false);

        $seed = Base32::decodeUpper($body['data']['seed']);
        [$authenticated, $response] = $this->restoreWebRequest($dependencies, 'login/enrollment', [
            'action' => 'confirm',
            'csrf' => $token,
            'totpCode' => self::authenticatorCode($seed),
        ]);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $body['status'], (string)$response->body());
        self::assertSame('no-store', $response->headers()->get('Cache-Control'));
        self::assertCount(10, $body['data']['codes']);
        self::assertTrue($authenticated->getAuthCompleted());
        self::assertTrue($authenticated->isLoggedIn());
        self::assertTrue($authenticated->getUserData()->isAdminApp);
        self::assertNull($authenticated->getPendingLogin());
        self::assertNull($recovery->resetMarker(1));
        self::assertSame($generation, $recovery->sessionGeneration(1));
        self::assertSame($generation, $authenticated->getTotpSessionGeneration());
        self::assertEquals(new TotpEnrollment(1, true, $seed), $enrollments->find(1));
        self::assertNotSame($pendingId, session_id());

        if (is_dir(UatPendingKeyStore::DIRECTORY)) {
            $code = $body['data']['codes'][0];
            session_id('');
            [$ordinary] = $this->restoreWebRequest($dependencies, 'login/login', []);
            self::assertNotNull($ordinary->getPendingKeyHandle());
            [$restricted, $response] = $this->restoreWebRequest($dependencies, 'bootstrap/getEnvironment');
            self::assertSame(403, (int)$response->code());
            self::assertFalse($restricted->isLoggedIn());
            [$completed, $response] = $this->restoreWebRequest($dependencies, 'login/challenge', [
                'action' => 'recover', 'csrf' => $ordinary->getCSRF(), 'verificationCode' => $code,
            ]);
            self::assertSame('OK', json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR)['status']);
            self::assertTrue($completed->getAuthCompleted());
            self::assertTrue($completed->getUserData()->isAdminApp);
            $lock = $dependencies[RequestLockPort::class];
            $lock->acquire();
            try {
                self::assertFalse($recovery->consume($completed->getTotpRecoveryProof()->version, $code));
            } finally {
                $lock->release();
            }
            $this->assertIngressClosed(false);
        }

        [, $options] = $this->restoreWebRequest($dependencies, 'login/recovery');
        $recoveryOptions = json_decode((string)$options->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $recoveryOptions['status']);
        [$administrator, $response] = $this->restoreWebRequest($dependencies, 'login/recovery', [
            'action' => 'reset-user',
            'csrf' => $recoveryOptions['data']['csrf'],
            'targetId' => '2',
            'verifiedLogin' => 'second',
            'confirmReset' => 'yes',
        ]);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $body['status'], (string)$response->body());
        self::assertTrue($administrator->getAuthCompleted());
        self::assertNotNull($recovery->resetMarker(2));
        self::assertNull($enrollments->find(2));
    }

    /** @return array{Session, Response} */
    private function restoreWebRequest(array $dependencies, string $route, ?array $post = null): array
    {
        if ($this->restoreIngress === null) {
            return $this->dispatchRestoreWebRequest($dependencies, $route, $post);
        }
        $result = $this->restoreIngress->request(
            $route, $post, true, fn(string $r, ?array $form) => $this->dispatchRestoreWebRequest($dependencies, $r, $form)
        );
        self::assertIsArray($result);

        return $result;
    }

    private function assertIngressClosed(bool $operator): void
    {
        self::assertSame(503, $this->restoreIngress->request('login/login', [], $operator));
    }

    /** @return array{Session, Response} */
    private function dispatchRestoreWebRequest(
        array $dependencies,
        string $route,
        ?array $post,
        array $server = [],
    ): array {
        $name = SessionLifecycleHandler::completionCookieName();
        $previousCookie = $_COOKIE[$name] ?? null;
        unset($_COOKIE[$name]);
        if (isset($this->restoreCompletionCookies[session_id()])) {
            $_COOKIE[$name] = $this->restoreCompletionCookies[session_id()];
        }
        $pendingCookie = LocalTotpChallenge::cookieName();
        if (isset($this->restorePendingCookies[session_id()])) {
            $_COOKIE[$pendingCookie] = $this->restorePendingCookies[session_id()];
        }
        $session = new Session();
        $factorOnly = in_array($route, ['login/challenge', 'login/enrollment'], true) && isset($_COOKIE[$pendingCookie]);
        $request = self::buildRequest($post === null ? 'get' : 'post', 'index.php', ['r' => $route],
            $post === null || $factorOnly ? ($post ?? []) : $post + ['user' => 'first', 'pass' => self::ADMIN_PASSWORD],
            [], $server + ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'synthetic restore operator', 'HTTPS' => 'on']);
        $container = $this->buildContainer($request, [Context::class => $session] + $dependencies);
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
            unset($_COOKIE[$name]);
            unset($_COOKIE[$pendingCookie]);
            if ($previousCookie !== null) {
                $_COOKIE[$name] = $previousCookie;
            }
        }

        return [$session, $container->get(Response::class)];
    }

    private static function authenticatorCode(string $seed, int $stepOffset = 0): string
    {
        $digest = hash_hmac('sha1', pack('J', intdiv(time(), 30) + $stepOffset), $seed, true);
        $bits = unpack('N', substr($digest, ord($digest[19]) & 0xf, 4))[1];

        return sprintf('%06d', ($bits & 0x7fffffff) % 1_000_000);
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
    private function withMutationWorker(
        PDO $pdo,
        callable $duringWait,
        string $mode = 'replace',
        string $expected = 'denied',
    ): void
    {
        $worker = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/RecoveryMutationWorker.inc', $mode],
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
            self::assertSame($expected . "\n", $result, (string)stream_get_contents($errors));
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

    private function interruptRevocationProcess(PDO $pdo, PDO $blocker): void
    {
        $worker = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/RecoveryMutationWorker.inc', 'revoke'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($worker);
        [$input, $output, $errors] = $pipes;
        stream_set_timeout($output, 10);
        stream_set_blocking($errors, false);
        try {
            $blocker->beginTransaction();
            $blocker->query('SELECT userId FROM TotpRecoverySet WHERE userId = 1 FOR UPDATE')->closeCursor();
            fwrite($input, $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n");
            $threadId = (int)fgets($output);
            self::assertGreaterThan(0, $threadId, (string)stream_get_contents($errors));
            fwrite($input, "start\n");
            $this->awaitLockingRead($blocker, $threadId, 'DELETE FROM TotpRecoverySet');
            self::assertTrue(proc_terminate($worker, 9));
            self::assertSame('', stream_get_contents($output));
        } finally {
            if ($blocker->inTransaction()) {
                $blocker->rollBack();
            }
            proc_terminate($worker);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($worker);
        }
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

        return new TotpRecoveryStorage($this->storage($pdo), $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);
    }

    private function installRecoverySchema(PDO $pdo): void
    {
        $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . '/schemas/40026112702.sql');
        foreach ($schema->parse('$$') as $statement) {
            $pdo->exec($statement);
        }
    }

    #[Test]
    public function mandatoryPolicyRequiresEnrolledAdministratorAndBlocksDisable(): void
    {
        $pdo = $this->restoreDatabaseWithUsers();
        $pdo->exec('UPDATE User SET isAdminApp = 1 WHERE id = 1');
        $pdo->exec('UPDATE User SET isAdminApp = 0 WHERE id = 2');
        $oldHash = Hash::hashMasterKey(self::OLD);
        $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?), (?, ?), (?, ?)')
            ->execute(['masterPwd', $oldHash, 'masterPasswordActivityLock', '1', 'lastupdatempass', '1']);
        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $separate = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $databaseName, 'root', getenv('DB_PASS') ?: '');
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('isInstalled')->willReturn(true);
        $wrapper = $this->createStub(PDOWrapper::class);
        $wrapper->method('build')->willReturn($separate);
        $lock = new MasterPasswordRequestLock($configData, $wrapper);
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $configData);
        $storage = $this->storage($pdo);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
        $recovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);

        $lock->acquire();
        try {
            $keys->set(self::OLD);

            // Default policy is optional
            self::assertFalse($recovery->isMandatory());
            self::assertNull($recovery->policySessionGeneration());

            // Non-admin cannot update mandatory policy
            try {
                $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    actorId: 2,
                    mandatory: true,
                    ipAddress: '127.0.0.1',
                    actorSessionGeneration: null,
                    policySessionGeneration: null,
                    actorIsAdminApp: true,
                ));
                self::fail('Expected non-admin policy update to fail');
            } catch (\SP\Domain\Totp\Exceptions\TotpPolicyException $e) {
                self::assertSame(\SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED, $e->getCode());
            }

            // Unenrolled application admin cannot enable mandatory policy
            try {
                $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    actorId: 1,
                    mandatory: true,
                    ipAddress: '127.0.0.1',
                    actorSessionGeneration: null,
                    policySessionGeneration: null,
                    actorIsAdminApp: true,
                ));
                self::fail('Expected unenrolled admin policy enable to fail');
            } catch (\SP\Domain\Totp\Exceptions\TotpPolicyException $e) {
                self::assertSame(\SP\Domain\Totp\Exceptions\TotpPolicyException::ACTOR_NOT_ENROLLED, $e->getCode());
            }

            // Self-service enrollment persists active enrollment, issues 10 codes, and audits totp.enroll
            $passHash = (string)$pdo->query('SELECT pass FROM User WHERE id = 1')->fetchColumn();
            $revision = TotpMutationProof::credentialRevision($passHash);
            $codes = $recovery->enroll(
                new \SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand(
                    1,
                    str_repeat("\x11", 20),
                    '123456',
                    time(),
                    $revision,
                    null,
                    '127.0.0.1',
                ),
                intdiv(time(), 30),
            );
            self::assertCount(10, $codes ?? []);
            self::assertTrue($recovery->hasEnrollment(1));
            self::assertTrue($enrollments->find(1)?->active);

            // Administrator can require authenticator for unenrolled enabled user 2
            self::assertTrue($recovery->requireByAdministrator(
                actorId: 1,
                targetId: 2,
                verifiedLogin: 'second',
                ipAddress: '127.0.0.1',
                actorSessionGeneration: $recovery->sessionGeneration(1),
            ));
            $user2Marker = $recovery->resetMarker(2);
            self::assertNotNull($user2Marker);
            self::assertNotNull($recovery->sessionGeneration(2));

            // Completing required enrollment clears marker, persists enrollment, and audits totp.enroll
            $now = time();
            $requiredCodes = $recovery->confirmReset(
                new TotpEnrollment(2, true, str_repeat("\x33", 20)),
                $user2Marker,
                $now,
                $now,
                intdiv($now, 30),
                null,
                '127.0.0.1',
            );
            self::assertCount(10, $requiredCodes ?? []);
            self::assertNull($recovery->resetMarker(2));
            self::assertTrue($enrollments->find(2)?->active);
            $requiredAudit = $pdo->query("SELECT description FROM EventLog WHERE action = 'totp.enroll' ORDER BY id DESC LIMIT 1")->fetchColumn();
            self::assertIsString($requiredAudit);
            self::assertStringContainsString('web_reset_or_required', $requiredAudit);

            // Mandatory enrollment confirmation is rejected while policy is optional
            $pdo->exec("INSERT INTO User (id, name, userGroupId, login, pass, userProfileId, hashSalt) VALUES
                (3, 'third', 1, 'third', 'synthetic hash', 1, 'synthetic salt'),
                (4, 'fourth', 1, 'fourth', 'synthetic hash', 1, 'synthetic salt')");
            $now = time();
            self::assertNull($recovery->confirmMandatoryEnrollment(
                new TotpEnrollment(3, true, str_repeat("\x22", 20)),
                $now,
                $now,
                intdiv($now, 30),
                '127.0.0.1',
                null,
                null,
            ));

            // Enrolled application admin can enable mandatory policy and bumps global policy session generation
            $enabled = $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                actorId: 1,
                mandatory: true,
                ipAddress: '127.0.0.1',
                actorSessionGeneration: $recovery->sessionGeneration(1),
                policySessionGeneration: null,
                actorIsAdminApp: true,
            ));
            self::assertTrue($enabled->changed);
            self::assertTrue($enabled->policy->mandatory);
            self::assertNotNull($enabled->policy->sessionGeneration);
            self::assertTrue($recovery->isMandatory());
            self::assertSame($enabled->policy->sessionGeneration, $recovery->policySessionGeneration());

            // Per-user require action is rejected server-side while site-wide mandatory policy is active
            self::assertFalse($recovery->requireByAdministrator(
                actorId: 1,
                targetId: 4,
                verifiedLogin: 'fourth',
                ipAddress: '127.0.0.1',
                actorSessionGeneration: $recovery->sessionGeneration(1),
            ));
            self::assertNull($recovery->resetMarker(4));
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.require'")->fetchColumn());

            $admittedGeneration = $recovery->sessionGeneration(3);
            $currentGeneration = str_repeat('c', 32);
            $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (3, ?)')
                ->execute([$currentGeneration]);
            $auditCount = (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.enroll'")->fetchColumn();
            $candidate = new TotpEnrollment(3, true, str_repeat("\x22", 20));
            foreach ([
                [$admittedGeneration, $enabled->policy->sessionGeneration],
                [$currentGeneration, null],
            ] as [$actorGeneration, $policyGeneration]) {
                self::assertNull($recovery->confirmMandatoryEnrollment(
                    $candidate, $now, $now, intdiv($now, 30), '127.0.0.1',
                    actorSessionGeneration: $actorGeneration,
                    policySessionGeneration: $policyGeneration,
                ));
                self::assertNull($recovery->currentVersion(3));
                self::assertSame($auditCount, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.enroll'")->fetchColumn());
            }

            // Current pending login can confirm mandatory enrollment.
            $mandatoryCodes = $recovery->confirmMandatoryEnrollment(
                $candidate, $now, $now, intdiv($now, 30), '127.0.0.1',
                actorSessionGeneration: $currentGeneration,
                policySessionGeneration: $enabled->policy->sessionGeneration,
            );
            self::assertCount(10, $mandatoryCodes ?? []);
            self::assertTrue($enrollments->find(3)?->active);

            // Disable is denied inside the transaction while mandatory policy is active
            $version = $recovery->currentVersion(1);
            self::assertNotNull($version);
            $proof = new TotpMutationProof(
                $version,
                'session-a',
                TotpMutationPurpose::PasswordAndAuthenticator,
                $now,
                $now,
                $revision,
            );
            self::assertFalse($recovery->disable(new \SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand(
                actorId: 1,
                targetId: 1,
                verifiedLogin: null,
                ipAddress: '127.0.0.1',
                actorSessionGeneration: $recovery->sessionGeneration(1),
                sessionBinding: 'session-a',
                proof: $proof,
            )));
            self::assertTrue($enrollments->find(1)?->active);

            // Disabling mandatory policy restores optional mode without rotating session generation
            $disabled = $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                actorId: 1,
                mandatory: false,
                ipAddress: '127.0.0.1',
                actorSessionGeneration: $recovery->sessionGeneration(1),
                policySessionGeneration: $enabled->policy->sessionGeneration,
                actorIsAdminApp: true,
            ));
            self::assertTrue($disabled->changed);
            self::assertFalse($disabled->policy->mandatory);
            self::assertFalse($recovery->isMandatory());
            self::assertSame($enabled->policy->sessionGeneration, $disabled->policy->sessionGeneration);
            $repeat = $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                1, false, '127.0.0.1', $recovery->sessionGeneration(1),
                $disabled->policy->sessionGeneration, actorIsAdminApp: true,
            ));
            self::assertFalse($repeat->changed);
            self::assertEquals($disabled->policy, $repeat->policy);
            self::assertSame(2, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.policy'")->fetchColumn());
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function preservedInactiveEnrollmentCannotBeOverwrittenAndRequiresProofOfPossessionActivation(): void
    {
        $pdo = $this->restoreDatabaseWithUsers();
        $oldHash = Hash::hashMasterKey(self::OLD);
        $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?), (?, ?), (?, ?)')
            ->execute(['masterPwd', $oldHash, 'masterPasswordActivityLock', '1', 'lastupdatempass', '1']);
        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $separate = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $databaseName, 'root', getenv('DB_PASS') ?: '');
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('isInstalled')->willReturn(true);
        $wrapper = $this->createStub(PDOWrapper::class);
        $wrapper->method('build')->willReturn($separate);
        $lock = new MasterPasswordRequestLock($configData, $wrapper);
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $configData);
        $storage = $this->storage($pdo);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
        $recovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);

        $lock->acquire();
        try {
            $keys->set(self::OLD);
            $preservedSeed = str_repeat("\x5a", 20);
            $enrollments->create(new TotpEnrollment(2, false, $preservedSeed));
            $passHash = (string)$pdo->query('SELECT pass FROM User WHERE id = 2')->fetchColumn();
            $revision = TotpMutationProof::credentialRevision($passHash);
            $step = intdiv(time(), 30);

            // Fresh enroll() must NOT overwrite a preserved inactive enrollment
            self::assertNull($recovery->enroll(
                new \SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand(
                    2,
                    str_repeat("\x99", 20),
                    '123456',
                    time(),
                    $revision,
                    null,
                    '127.0.0.1',
                ),
                $step,
            ));
            $stillInactive = $enrollments->find(2);
            self::assertNotNull($stillInactive);
            self::assertFalse($stillInactive->active);
            self::assertSame($preservedSeed, $stillInactive->seed);

            // Wrong credential revision rejects activation
            self::assertNull($recovery->activateInactive(
                new \SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand(2, '123456', str_repeat('0', 64), null, '127.0.0.1'),
                $step,
            ));
            self::assertFalse($enrollments->find(2)?->active);

            // Valid proof-of-possession activation preserves seed, activates row, issues 10 codes, and audits
            $codes = $recovery->activateInactive(
                new \SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand(2, '123456', $revision, null, '127.0.0.1'),
                $step,
            );
            self::assertCount(10, $codes ?? []);
            $activated = $enrollments->find(2);
            self::assertNotNull($activated);
            self::assertTrue($activated->active);
            self::assertSame($preservedSeed, $activated->seed);

            // Already-active row cannot be activated again
            self::assertNull($recovery->activateInactive(
                new \SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand(2, '123456', $revision, null, '127.0.0.1'),
                $step + 1,
            ));

            // Audit recorded totp.enroll with inactive_enrollment_activated
            $audit = $pdo->query("SELECT description FROM EventLog WHERE action = 'totp.enroll' ORDER BY id DESC LIMIT 1")->fetchColumn();
            self::assertIsString($audit);
            self::assertStringContainsString('inactive_enrollment_activated', $audit);
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    #[Test]
    public function mandatoryPolicyUpdateRejectsIneligibleActorsStaleGenerationsAndMaintenance(): void
    {
        $pdo = $this->restoreDatabaseWithUsers();
        $pdo->exec('UPDATE User SET isAdminApp = 1 WHERE id IN (1, 2)');
        $pdo->exec("INSERT INTO User (id, name, userGroupId, login, pass, userProfileId, hashSalt, isAdminApp, isDisabled) VALUES
            (3, 'third', 1, 'third', 'synthetic hash', 1, 'synthetic salt', 1, 0),
            (4, 'fourth', 1, 'fourth', 'synthetic hash', 1, 'synthetic salt', 1, 1)");
        $oldHash = Hash::hashMasterKey(self::OLD);
        $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?), (?, ?), (?, ?)')
            ->execute(['masterPwd', $oldHash, 'masterPasswordActivityLock', '1', 'lastupdatempass', '1']);
        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $separate = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . $databaseName, 'root', getenv('DB_PASS') ?: '');
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('isInstalled')->willReturn(true);
        $wrapper = $this->createStub(PDOWrapper::class);
        $wrapper->method('build')->willReturn($separate);
        $lock = new MasterPasswordRequestLock($configData, $wrapper);
        $keys = new ValidatedMasterKeyStore(new StatelessMasterKeyStore($this->context), $lock, $configData);
        $storage = $this->storage($pdo);
        $enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
        $recovery = new TotpRecoveryStorage($storage, $lock, new HashServiceAdapter(), $enrollments, $this->preparedSql);

        $assertPolicyCode = static function (callable $op, int $expectedCode): void {
            try {
                $op();
                self::fail("Expected TotpPolicyException code {$expectedCode}");
            } catch (\SP\Domain\Totp\Exceptions\TotpPolicyException $e) {
                self::assertSame($expectedCode, $e->getCode());
            }
        };

        $lock->acquire();
        try {
            $keys->set(self::OLD);

            // Admin 1 has active enrollment; Admin 2 has preserved inactive enrollment; Admin 3 has none; Admin 4 is disabled with active enrollment
            $enrollments->create(new TotpEnrollment(1, true, str_repeat("\x11", 20)));
            $enrollments->create(new TotpEnrollment(2, false, str_repeat("\x22", 20)));
            $enrollments->create(new TotpEnrollment(4, true, str_repeat("\x44", 20)));

            // 1. Admin 2 has only preserved inactive enrollment -> ACTOR_NOT_ENROLLED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    2, true, '127.0.0.1', null, null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::ACTOR_NOT_ENROLLED,
            );

            // 2. Admin 3 has no enrollment even though Admin 1 is enrolled -> ACTOR_NOT_ENROLLED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    3, true, '127.0.0.1', null, null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::ACTOR_NOT_ENROLLED,
            );

            // 3. Disabled admin 4 -> DENIED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    4, true, '127.0.0.1', null, null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED,
            );

            // 4. Deleted/nonexistent actor -> DENIED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    999, true, '127.0.0.1', null, null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED,
            );

            // 5. Maintenance active -> MAINTENANCE_ACTIVE
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    1, true, '127.0.0.1', null, null, actorIsAdminApp: true, maintenanceActive: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::MAINTENANCE_ACTIVE,
            );

            // 6. Reset-pending own enrollment on Admin 1 -> ACTOR_NOT_ENROLLED
            $pdo->prepare('INSERT INTO TotpWebState (userId, resetMarker) VALUES (1, ?) ON DUPLICATE KEY UPDATE resetMarker = VALUES(resetMarker)')
                ->execute([random_bytes(16)]);
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    1, true, '127.0.0.1', null, null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::ACTOR_NOT_ENROLLED,
            );
            $pdo->exec('UPDATE TotpWebState SET resetMarker = NULL WHERE userId = 1');

            // 7. Stale actor session generation -> DENIED
            $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (1, ?)')->execute([str_repeat('a', 32)]);
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    1, true, '127.0.0.1', str_repeat('b', 32), null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED,
            );

            // 8. Valid enable by Admin 1 commits mandatory=true, fresh policy generation, and one totp.policy audit row
            $enabled = $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                1, true, '127.0.0.1', str_repeat('a', 32), null, actorIsAdminApp: true,
            ));
            self::assertTrue($enabled->policy->mandatory);
            self::assertNotNull($enabled->policy->sessionGeneration);
            $auditCount = (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.policy'")->fetchColumn();
            self::assertSame(1, $auditCount);

            // 9. Stale policy session generation -> DENIED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    1, false, '127.0.0.1', str_repeat('a', 32), null, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED,
            );

            // 10. No-op enable when already enabled leaves generation unchanged and writes no extra audit row
            $noop = $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                1, true, '127.0.0.1', str_repeat('a', 32), $enabled->policy->sessionGeneration, actorIsAdminApp: true,
            ));
            self::assertFalse($noop->changed);
            self::assertSame($enabled->policy->sessionGeneration, $noop->policy->sessionGeneration);
            self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM EventLog WHERE action = 'totp.policy'")->fetchColumn());

            // 10b. Admin 2 with preserved inactive enrollment cannot disable mandatory policy -> ACTOR_NOT_ENROLLED
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    2, false, '127.0.0.1', null, $enabled->policy->sessionGeneration, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::ACTOR_NOT_ENROLLED,
            );

            // 11. Demoted Admin 1 (isAdminApp = 0) cannot disable policy -> DENIED
            $pdo->exec('UPDATE User SET isAdminApp = 0 WHERE id = 1');
            $assertPolicyCode(
                static fn() => $recovery->updatePolicy(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand(
                    1, false, '127.0.0.1', str_repeat('a', 32), $enabled->policy->sessionGeneration, actorIsAdminApp: true,
                )),
                \SP\Domain\Totp\Exceptions\TotpPolicyException::DENIED,
            );
        } finally {
            $keys->clear();
            $lock->release();
        }
    }

    private function installWebSchema(PDO $pdo): void
    {
        foreach (['40026112801', '40026112802', '40026120201'] as $version) {
            $schema = (new DatabaseFileFactory())->create(dirname(__DIR__, 4) . "/schemas/$version.sql");
            foreach ($schema->parse('$$') as $statement) {
                $pdo->exec($statement);
            }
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
