<?php
/**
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

namespace SP\Tests\Domain\Export\Services;

use DOMElement;
use Generator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Core\Bootstrap\BootstrapBase;
use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Domain\Api\Ports\ApiService;
use SP\Domain\File\Ports\FileSystemService;
use SP\Modules\Api\Controllers\ApiControllerHelper;
use SP\Modules\Api\Controllers\Config\BackupController;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Domain\Config\Services\ConfigFile;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\File\XmlFileStorage;
use PharData;
use Psr\Log\NullLogger;
use SP\Domain\Core\Ports\AppPaths;
use SP\Infrastructure\File\ArchiveHandlerFactory;
use SP\Infrastructure\File\FileHandlerFactory;
use SP\Modules\Cli\Commands\BackupCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\FileException;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Crypt\Adapters\HashServiceAdapter;
use SP\Domain\Database\Dtos\DatabaseTables;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Database\Ports\DatabaseUtilInterface;
use SP\Domain\Database\Ports\QueryDataInterface;
use SP\Domain\Export\Dtos\BackupFile as BackupFileDto;
use SP\Domain\Export\Dtos\BackupFiles;
use SP\Domain\Export\Dtos\BackupType;
use SP\Domain\Export\Ports\XmlAccountExportService;
use SP\Domain\Export\Ports\XmlCategoryExportService;
use SP\Domain\Export\Ports\XmlClientExportService;
use SP\Domain\Export\Ports\XmlTagExportService;
use SP\Domain\Export\Services\BackupFile;
use SP\Domain\Export\Services\XmlExport;
use SP\Domain\File\Ports\ArchiveHandlerFactoryInterface;
use SP\Domain\File\Ports\FileHandlerFactoryInterface;
use SP\Domain\File\Ports\ArchiveHandlerInterface;
use SP\Domain\File\Ports\DirectoryHandlerService;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Infrastructure\Database\QueryFactoryAdapter;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Characterization tests for pre-completion destructive cleanup, partial artifact retention,
 * SQL dump edge cases, and premature hash persistence in BackupFile and XmlExport.
 */
#[Group('unitary')]
final class BackupExportAtomicityTest extends UnitaryTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'syspass-backup-atomicity-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    #[Test]
    public function backupRetainsPreviousArchivesWhenTotpTableIsMissing(): void
    {
        $priorApp = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_app-priorhash123.tar.gz';
        $priorDb = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_db-priorhash123.tar.gz';
        file_put_contents($priorApp, 'prior-app-archive');
        file_put_contents($priorDb, 'prior-db-archive');

        $configData = (new ConfigData())
            ->setDbName('syspass_test')
            ->setBackupHash('priorhash123');

        $configFile = $this->createMock(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($configData);
        $configFile->expects(self::never())->method('save');

        $database = $this->createStub(DatabaseInterface::class);
        $database->method('withReadSnapshot')->willReturnCallback(static fn(callable $read) => $read());
        $database->method('doFetchWithOptions')->willReturnCallback(static function (QueryDataInterface $query): Generator {
            $statement = $query->getQuery()->getStatement();
            if (preg_match('/^SHOW CREATE TABLE `([^`]+)`$/', $statement, $matches) === 1 && $matches[1] !== 'TotpEnrollment') {
                yield ['Create Table' => "CREATE TABLE `{$matches[1]}` (`id` int)"];
            }
        });

        $backupFiles = new BackupFiles(
            new BackupFileDto(BackupType::app, 'newhash456', $this->tempDir, 'tar'),
            new BackupFileDto(BackupType::db, 'newhash456', $this->tempDir, 'sql')
        );

        $service = new BackupFile(
            $configFile,
            $this->eventDispatcherStub,
            $this->context,
            $database,
            $this->createStub(DatabaseUtilInterface::class),
            new FileHandlerFactory(),
            $this->createConfiguredStub(ArchiveHandlerFactoryInterface::class, ['create' => $this->createStub(ArchiveHandlerInterface::class)]),
            $backupFiles,
            new QueryFactoryAdapter(),
            new \SP\Infrastructure\File\FileSystemAdapter()
        );

        try {
            $service->doBackup($this->tempDir, APP_PATH);
            self::fail('Expected ServiceException on missing schema');
        } catch (ServiceException $e) {
            self::assertSame('Error while doing the backup', $e->getMessage());
        }

        self::assertFileExists($priorApp);
        self::assertFileExists($priorDb);
        self::assertSame('prior-app-archive', file_get_contents($priorApp));
        self::assertSame('prior-db-archive', file_get_contents($priorDb));
        self::assertSame('priorhash123', $configData->getBackupHash());
        self::assertEqualsCanonicalizing(
            ['.', '..', '.syspass-backup.lock', basename($priorApp), basename($priorDb)],
            scandir($this->tempDir)
        );
    }

    #[Test]
    public function backupRetainsPreviousArchivesWhenAppArchivingFails(): void
    {
        $lockPath = $this->tempDir . '/.syspass-backup.lock';
        touch($lockPath);
        chmod($lockPath, 0444);
        self::assertFalse(is_writable($lockPath));

        $priorApp = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_app-priorhash123.tar.gz';
        $priorDb = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_db-priorhash123.tar.gz';
        file_put_contents($priorApp, 'prior-app-archive');
        file_put_contents($priorDb, 'prior-db-archive');

        $newDbGz = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_db-newhash456.tar.gz';

        $configData = (new ConfigData())
            ->setDbName('syspass_test')
            ->setBackupHash('priorhash123');

        $configFile = $this->createMock(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($configData);
        $configFile->expects(self::never())->method('save');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('withReadSnapshot')->willReturnCallback(static fn(callable $read) => $read());
        $database->method('doFetchWithOptions')->willReturnCallback(
            static function (QueryDataInterface $queryData): Generator {
                $stmt = $queryData->getQuery()->getStatement();

                if (preg_match('/^SHOW CREATE TABLE `([^`]+)`$/', $stmt, $matches) === 1) {
                    $name = $matches[1];

                    if (str_ends_with($name, '_v')) {
                        return (static function () use ($name): Generator {
                            yield ['View' => $name, 'Create View' => "CREATE VIEW `{$name}` AS SELECT 1"];
                        })();
                    }

                    return (static function () use ($name): Generator {
                        yield ['Table' => $name, 'Create Table' => "CREATE TABLE `{$name}` (`id` int)"];
                    })();
                }

                return (static function (): Generator {
                    yield from [];
                })();
            }
        );

        $dbArchiveHandler = $this->createMock(ArchiveHandlerInterface::class);
        $dbArchiveHandler->expects(self::once())
            ->method('compressFile')
            ->willReturnCallback(static function (string $dump): string {
                self::assertSame(0600, fileperms($dump) & 0777);
                self::assertSame(0700, fileperms(dirname($dump)) & 0777);
                $archive = substr($dump, 0, -4) . '.tar.gz';
                file_put_contents($archive, 'new-db-archive');

                return $archive;
            });

        $appArchiveHandler = $this->createMock(ArchiveHandlerInterface::class);
        $appArchiveHandler->expects(self::once())
            ->method('compressDirectory')
            ->willReturnCallback(function () use ($priorApp, $priorDb): never {
                self::assertFileExists($priorApp);
                self::assertFileExists($priorDb);
                $competingLock = fopen($this->tempDir . '/.syspass-backup.lock', 'r');
                self::assertIsResource($competingLock);
                try {
                    self::assertFalse(flock($competingLock, LOCK_EX | LOCK_NB));
                } finally {
                    fclose($competingLock);
                }

                throw FileException::error('Disk full during app archive');
            });

        $backupFiles = new BackupFiles(
            new BackupFileDto(BackupType::app, 'newhash456', $this->tempDir, 'tar'),
            new BackupFileDto(BackupType::db, 'newhash456', $this->tempDir, 'sql')
        );

        $service = new BackupFile(
            $configFile,
            $this->eventDispatcherStub,
            $this->context,
            $database,
            $this->createStub(DatabaseUtilInterface::class),
            new FileHandlerFactory(),
            $this->archiveFactory($dbArchiveHandler, $appArchiveHandler),
            $backupFiles,
            new QueryFactoryAdapter(),
            new \SP\Infrastructure\File\FileSystemAdapter()
        );

        try {
            $service->doBackup($this->tempDir, APP_PATH);
            self::fail('Expected ServiceException when app archive fails');
        } catch (ServiceException $e) {
            self::assertSame('Error while doing the backup', $e->getMessage());
        }

        self::assertFileExists($priorApp);
        self::assertFileExists($priorDb);
        self::assertSame('prior-app-archive', file_get_contents($priorApp));
        self::assertSame('prior-db-archive', file_get_contents($priorDb));
        self::assertFileDoesNotExist($newDbGz);
        self::assertEqualsCanonicalizing(
            ['.', '..', '.syspass-backup.lock', basename($priorApp), basename($priorDb)],
            scandir($this->tempDir)
        );
        self::assertSame('priorhash123', $configData->getBackupHash());
    }

    #[Test]
    public function backupTablesSerializesEmptyStringsAndNullAsValidSql(): void
    {
        $configData = (new ConfigData())->setDbName('syspass_test');

        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($configData);

        $written = [];
        $dbFileHandler = $this->createMock(FileHandlerInterface::class);
        $dbFileHandler->method('write')->willReturnCallback(
            static function (string $chunk) use (&$written, $dbFileHandler): FileHandlerInterface {
                $written[] = $chunk;

                return $dbFileHandler;
            }
        );
        $dbFileHandler->method('getFile')->willReturn($this->tempDir . DIRECTORY_SEPARATOR . 'dump.sql');

        $databaseUtil = $this->createStub(DatabaseUtilInterface::class);
        $databaseUtil->method('escape')->willReturnCallback(static fn(string $v): string => "'{$v}'");

        $tablesCount = count(DatabaseTables::TABLES);
        $database = $this->createMock(DatabaseInterface::class);
        $database->method('withReadSnapshot')->willReturnCallback(static fn(callable $read) => $read());
        $database->expects(self::exactly($tablesCount * 2 - 2))
            ->method('doFetchWithOptions')
            ->willReturnCallback(static function (QueryDataInterface $queryData): Generator {
                $stmt = $queryData->getQuery()->getStatement();

                if (preg_match('/^SHOW CREATE TABLE `([^`]+)`$/', $stmt, $matches) === 1) {
                    $name = $matches[1];

                    return str_ends_with($name, '_v')
                        ? (static function () use ($name): Generator {
                            yield ['View' => $name, 'Create View' => "CREATE VIEW `{$name}` AS SELECT 1"];
                        })()
                        : (static function () use ($name): Generator {
                            yield ['Table' => $name, 'Create Table' => "CREATE TABLE `{$name}` (`id` int)"];
                        })();
                }

                if ($stmt === 'SELECT * FROM `Account`') {
                    return (static function (): Generator {
                        yield [1, '', null, 'ok'];
                    })();
                }

                return (static function (): Generator {
                    yield from [];
                })();
            });

        $backupFiles = new BackupFiles(
            new BackupFileDto(BackupType::app, 'h1', $this->tempDir, 'tar'),
            new BackupFileDto(BackupType::db, 'h1', $this->tempDir, 'sql')
        );

        $fileFactory = $this->createConfiguredStub(FileHandlerFactoryInterface::class, ['create' => $dbFileHandler]);
        $service = new BackupFile(
            $configFile,
            $this->eventDispatcherStub,
            $this->context,
            $database,
            $databaseUtil,
            $fileFactory,
            $this->publishingArchiveFactory(),
            $backupFiles,
            new QueryFactoryAdapter(),
            new \SP\Infrastructure\File\FileSystemAdapter()
        );

        $service->doBackup($this->tempDir, APP_PATH);

        $sql = implode('', $written);
        self::assertStringContainsString("INSERT INTO `Account` VALUES(1,'',NULL,'ok');", $sql);
    }

    #[Test]
    public function xmlExportGenerationFailurePreservesPriorExportsAndHash(): void
    {
        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                    ->buildUserData()
                    ->mutate([
                        'login' => 'export_user',
                        'userGroupName' => 'Admins',
                    ])
            )
        );

        $priorExportGz = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_export-oldhash999.tar.gz';
        $priorExportXml = $this->tempDir . DIRECTORY_SEPARATOR . 'sysPass_export-oldhash999.xml';
        file_put_contents($priorExportGz, 'prior-export-gz');
        file_put_contents($priorExportXml, '<Root/>');

        $configData = (new ConfigData())->setExportHash('oldhash999');

        $configFile = $this->createMock(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($configData);
        $configFile->method('reload')->willReturn($configData);
        $configFile->expects(self::never())->method('save');

        $dirHandler = $this->createMock(DirectoryHandlerService::class);
        $dirHandler->expects(self::once())->method('checkOrCreate');
        $dirHandler->method('getPath')->willReturn($this->tempDir);

        $categoryExport = $this->createStub(XmlCategoryExportService::class);
        $categoryExport->method('export')->willReturn(new DOMElement('Categories'));

        $clientExport = $this->createStub(XmlClientExportService::class);
        $clientExport->method('export')->willReturn(new DOMElement('Clients'));

        $tagExport = $this->createStub(XmlTagExportService::class);
        $tagExport->method('export')->willReturn(new DOMElement('Tags'));

        $accountExport = $this->createMock(XmlAccountExportService::class);
        $accountExport->expects(self::once())
            ->method('export')
            ->willThrowException(new RuntimeException('Account export interrupted'));

        $xmlExport = new XmlExport(
            $configFile,
            $this->eventDispatcherStub,
            $this->context,
            $this->createStub(PhpExtensionCheckerService::class),
            $clientExport,
            $accountExport,
            $categoryExport,
            $tagExport,
            $this->createStub(CryptInterface::class),
            new HashServiceAdapter()
        );

        try {
            $xmlExport->export($dirHandler);
            self::fail('Expected ServiceException on account export failure');
        } catch (ServiceException $e) {
            self::assertSame('Error while exporting', $e->getMessage());
        }

        self::assertSame('prior-export-gz', file_get_contents($priorExportGz));
        self::assertSame('<Root/>', file_get_contents($priorExportXml));
        self::assertSame('oldhash999', $configData->getExportHash());
        self::assertSame(['.', '..', '.syspass-export.lock', basename($priorExportGz), basename($priorExportXml)], scandir($this->tempDir));
    }

    #[Test]
    #[TestWith([true], 'raw export keeps a published Web archive independent of config cache writes')]
    #[TestWith([false], 'raw export without a Web archive still reaches the cache write')]
    public function rawExportCacheFailureCannotChangeAPublishedWebArchiveReference(bool $hasWebArchive): void
    {
        $this->context->setUserData(new UserDto(login: 'export_user', userGroupName: 'Admins'));
        $priorHash = 'previouswebexport';
        $archive = new BackupFileDto(BackupType::export, $priorHash, $this->tempDir, 'tar.gz');
        $priorBytes = "synthetic archive bytes\x00";
        if ($hasWebArchive) {
            file_put_contents((string)$archive, $priorBytes);
        }

        $oldRaw = (string)$archive->withExtension('xml');
        file_put_contents($oldRaw, '<Root/>');

        $storage = new XmlFileStorage(new FileHandler($this->tempDir . '/config.xml', 'w+b'));
        $initial = (new ConfigData())->setPasswordSalt('synthetic-export-salt')->setExportHash($priorHash);
        $storage->save($initial->getAttributes(), 'config');

        $cacheFaultTriggered = false;
        $warmCache = $this->createStub(FileCacheService::class);
        $warmCache->method('exists')->willReturn(true);
        $warmCache->method('loadWith')->willReturn($initial);
        $warmCache->method('save')->willReturnCallback(static function () use (&$cacheFaultTriggered): never {
            $cacheFaultTriggered = true;
            throw FileException::error('Synthetic config cache write failure');
        });
        $coldCache = $this->createStub(FileCacheService::class);
        $coldCache->method('exists')->willReturn(false);
        $config = new ConfigFile($storage, $warmCache, $this->context);

        $dirHandler = $this->createStub(DirectoryHandlerService::class);
        $dirHandler->method('getPath')->willReturn($this->tempDir);
        $categoryExport = $this->createStub(XmlCategoryExportService::class);
        $categoryExport->method('export')->willReturn(new DOMElement('Categories'));
        $clientExport = $this->createStub(XmlClientExportService::class);
        $clientExport->method('export')->willReturn(new DOMElement('Clients'));
        $tagExport = $this->createStub(XmlTagExportService::class);
        $tagExport->method('export')->willReturn(new DOMElement('Tags'));
        $accountExport = $this->createStub(XmlAccountExportService::class);
        $accountExport->method('export')->willReturn(new DOMElement('Accounts'));

        $export = new XmlExport(
            $config,
            $this->eventDispatcherStub,
            $this->context,
            $this->createStub(PhpExtensionCheckerService::class),
            $clientExport,
            $accountExport,
            $categoryExport,
            $tagExport,
            $this->createStub(CryptInterface::class),
            new HashServiceAdapter()
        );

        $rawFile = null;
        try {
            $rawFile = $export->export($dirHandler);
        } catch (FileException $e) {
            self::assertSame('Synthetic config cache write failure', $e->getMessage());
        }

        $reloaded = new ConfigFile($storage, $coldCache, $this->context);
        $persistedHash = $reloaded->getConfigData()->getExportHash();
        if ($hasWebArchive) {
            self::assertSame($priorHash, $persistedHash);
            self::assertSame($priorBytes, file_get_contents((string)$archive->withHash($persistedHash)));
            self::assertFalse($cacheFaultTriggered);
            self::assertIsString($rawFile);
            self::assertStringEndsWith('.xml', $rawFile);
            self::assertFileExists($rawFile);
            self::assertFileDoesNotExist($oldRaw);
        } else {
            self::assertTrue($cacheFaultTriggered);
            self::assertNull($rawFile);
            self::assertNotNull($persistedHash);
            self::assertNotSame($priorHash, $persistedHash);
            self::assertFileExists((string)$archive->withHash($persistedHash)->withExtension('xml'));
        }
    }

    #[Test]
    public function cliCustomDestinationControlsBothArchivesTheLockAndPruning(): void
    {
        $default = $this->tempDir . '/configured';
        $application = $this->tempDir . '/source';
        $destination = $application . '/requested[2026]';
        mkdir($default);
        mkdir($application);
        mkdir($destination);

        $defaultArchive = $default . '/sysPass_db-priorhash123.tar.gz';
        $defaultApp = $default . '/sysPass_app-priorhash123.tar.gz';
        $priorArchive = $destination . '/sysPass_db-oldhash.tar.gz';
        $lockPath = $destination . '/.syspass-backup.lock';
        file_put_contents($defaultArchive, 'configured backup');
        file_put_contents($defaultApp, 'configured application backup');
        file_put_contents($priorArchive, 'custom backup');
        file_put_contents($application . '/fixture.php', '<?php // synthetic app');
        touch($lockPath);
        chmod($lockPath, 0444);
        self::assertFalse(is_writable($lockPath));

        $configData = (new ConfigData())->setDbName('syspass_test')->setBackupHash('stale-bootstrap-hash')->setInstalled(true);
        $config = $this->createMock(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);
        $config->expects(self::once())->method('getPersistedBackupHash')->willReturn('priorhash123');
        $config->expects(self::never())->method('save');
        $paths = $this->createConfiguredStub(AppPaths::class, [
            'getBackupPath' => $default,
            'getApplicationPath' => $application,
        ]);
        $db = $this->createStub(DatabaseInterface::class);
        $db->method('withReadSnapshot')->willReturnCallback(static fn(callable $read) => $read());
        $db->method('doFetchWithOptions')->willReturnCallback(static function (QueryDataInterface $query) use ($application): Generator {
            if (preg_match('/^SHOW CREATE TABLE `([^`]+)`$/', $query->getQuery()->getStatement(), $matches) !== 1) {
                return;
            }

            if ($matches[1] === 'TotpEnrollment') {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($application)));
                $found = false;
                foreach ($files as $file) {
                    if ($file->getBasename() === 'sysPass_db-newhash456.sql') {
                        self::assertSame(0600, $file->getPerms() & 0777);
                        self::assertSame(0700, fileperms($file->getPath()) & 0777);
                        $found = true;
                        break;
                    }
                }
                self::assertTrue($found);
            }

            $name = $matches[1];
            yield str_ends_with($name, '_v')
                ? ['Create View' => "CREATE VIEW `$name` AS SELECT 1"]
                : ['Create Table' => "CREATE TABLE `$name` (`id` int)"];
        });
        $files = new BackupFiles(
            new BackupFileDto(BackupType::app, 'newhash456', $default, 'tar'),
            new BackupFileDto(BackupType::db, 'newhash456', $default, 'sql'),
        );
        $archiveFactory = new ArchiveHandlerFactory(new \SP\Core\PhpExtensionChecker());
        $service = new BackupFile($config, $this->eventDispatcherStub, $this->context, $db,
            $this->createStub(DatabaseUtilInterface::class), new FileHandlerFactory(), $archiveFactory,
            $files, new QueryFactoryAdapter(), new \SP\Infrastructure\File\FileSystemAdapter());
        $command = new CommandTester(new BackupCommand($service, new NullLogger(), $config, $paths));
        $oldUmask = umask(0022);
        $previous = getenv('BACKUP_PATH');
        putenv('BACKUP_PATH=' . $default);
        try {
            $heldLock = fopen($lockPath, 'rb');
            self::assertIsResource($heldLock);
            try {
                self::assertTrue(flock($heldLock, LOCK_EX | LOCK_NB));
                $blocked = $command->execute(['--path' => $destination], ['interactive' => false]);
                self::assertSame(Command::FAILURE, $blocked);
                self::assertStringContainsString('Unable to acquire the backup lock', $command->getDisplay());
                self::assertSame('custom backup', file_get_contents($priorArchive));
                self::assertFileDoesNotExist($destination . '/sysPass_db-newhash456.sql');
            } finally {
                fclose($heldLock);
            }

            $status = $command->execute(['--path' => $destination], ['interactive' => false]);
        } finally {
            putenv($previous === false ? 'BACKUP_PATH' : 'BACKUP_PATH=' . $previous);
            umask($oldUmask);
        }
        self::assertSame(Command::SUCCESS, $status, $command->getDisplay());
        self::assertSame('configured backup', file_get_contents($defaultArchive));
        self::assertEqualsCanonicalizing(['.', '..', basename($defaultApp), basename($defaultArchive)], scandir($default));
        self::assertFileDoesNotExist($priorArchive);
        self::assertSame('stale-bootstrap-hash', $configData->getBackupHash());

        foreach (['app', 'db'] as $type) {
            $artifact = $destination . "/sysPass_$type-newhash456.tar.gz";
            self::assertFileExists($artifact);
            self::assertSame(0600, fileperms($artifact) & 0777);
        }

        $appArchive = new PharData($destination . '/sysPass_app-newhash456.tar.gz');
        $compressedDb = file_get_contents($destination . '/sysPass_db-newhash456.tar.gz');
        self::assertIsString($compressedDb);
        $dbTar = gzdecode($compressedDb);
        self::assertIsString($dbTar);
        $dbArchivePath = $this->tempDir . '/inspect-db.tar';
        file_put_contents($dbArchivePath, $dbTar);
        $dbArchive = new PharData($dbArchivePath);
        self::assertCount(1, $appArchive);
        self::assertArrayHasKey('fixture.php', $appArchive);
        self::assertStringContainsString('CREATE TABLE `TotpEnrollment`',
            $dbArchive['sysPass_db-newhash456.sql']->getContent());
        self::assertFileDoesNotExist($destination . '/sysPass_db-newhash456.sql');

        $lock = fopen($lockPath, 'rb');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        } finally {
            fclose($lock);
        }
        $status = $command->execute(['--path' => $default], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $status, $command->getDisplay());
        self::assertSame('configured backup', file_get_contents($defaultArchive));
        self::assertSame('configured application backup', file_get_contents($defaultApp));
        self::assertSame('stale-bootstrap-hash', $configData->getBackupHash());
        foreach (['app', 'db'] as $type) {
            $artifact = $default . "/sysPass_$type-newhash456.tar.gz";
            self::assertFileExists($artifact);
            self::assertSame(0600, fileperms($artifact) & 0777);
        }
    }

    #[Test]
    public function apiReturnsThePublishedArchivePathsAfterACollision(): void
    {
        $files = $this->backupPaths('collision');
        file_put_contents((string)$files->getDbBackupFileCompressed(), 'prior-db');
        file_put_contents((string)$files->getAppBackupFileCompressed(), 'prior-app');
        $webFiles = $files->withHash('web');
        file_put_contents((string)$webFiles->getDbBackupFileCompressed(), 'web-db');
        file_put_contents((string)$webFiles->getAppBackupFileCompressed(), 'web-app');
        $configData = (new ConfigData())->setDbName('synthetic')->setBackupHash('web');
        $config = $this->createMock(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);
        $config->method('getPersistedBackupHash')->willReturn('web');
        $config->expects(self::never())->method('save');
        $backup = $this->buildPublishingBackup($config, $files, new \SP\Infrastructure\File\FileSystemAdapter());

        $paths = new PathsContext();
        $paths[Path::BACKUP] = $this->tempDir;
        $paths[Path::APP] = APP_PATH;
        $this->context->setTrasientKey(BootstrapBase::CONTEXT_ACTION_NAME, 'backup');
        $helper = new ApiControllerHelper($config, $this->context, $this->eventDispatcherStub);
        $api = new BackupController($helper, $this->createStub(ApiService::class), $backup, $paths);

        $response = $api->backupAction();
        self::assertIsArray($response->extra);
        $published = $response->extra['files'];
        self::assertSame('web', $configData->getBackupHash());
        self::assertNotSame((string)$files->getDbBackupFileCompressed(), $published['db']);
        self::assertNotSame((string)$files->getAppBackupFileCompressed(), $published['app']);
        self::assertSame('web-db', file_get_contents((string)$webFiles->getDbBackupFileCompressed()));
        self::assertSame('web-app', file_get_contents((string)$webFiles->getAppBackupFileCompressed()));
        self::assertFileExists($published['db']);
        self::assertFileExists($published['app']);
        self::assertFileDoesNotExist((string)$files->getDbBackupFileCompressed());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function standaloneBackupUsesPersistedWebHashAndSkipsUnsafePruning(bool $readable): void
    {
        $stale = $this->backupPaths('old');
        $current = $this->backupPaths('current');
        foreach ([$stale, $current] as $pair) {
            file_put_contents((string)$pair->getDbBackupFileCompressed(), $pair->getHash() . '-db');
            file_put_contents((string)$pair->getAppBackupFileCompressed(), $pair->getHash() . '-app');
        }
        $storage = new XmlFileStorage(new FileHandler($this->tempDir . '/config.xml', 'w+'));
        $storage->save(['backup_hash' => 'old'], 'config');

        $startup = (new ConfigData())->setDbName('synthetic')->setBackupHash('old');
        $cache = $this->createMock(FileCacheService::class);
        $cache->expects(self::never())->method('exists');
        $cache->expects(self::never())->method('loadWith');
        $config = new ConfigFile($storage, $cache, $this->context, $startup);

        // The Web backup publishes after this service has loaded the old configuration.
        $storage->save(['backup_hash' => 'current'], $readable ? 'config' : 'unexpected-root');
        $backup = $this->buildPublishingBackup($config, $this->backupPaths('standalone'), new \SP\Infrastructure\File\FileSystemAdapter());
        $published = $backup->doBackup($this->tempDir, APP_PATH, publishForWeb: false);

        self::assertFileExists((string)$published->getAppBackupFileCompressed());
        self::assertFileExists((string)$published->getDbBackupFileCompressed());
        self::assertFileExists((string)$current->getAppBackupFileCompressed());
        self::assertFileExists((string)$current->getDbBackupFileCompressed());
        if ($readable) {
            self::assertFileDoesNotExist((string)$stale->getDbBackupFileCompressed());
        } else {
            self::assertFileExists((string)$stale->getDbBackupFileCompressed());
            self::assertFileExists((string)$stale->getAppBackupFileCompressed());
        }
    }

    #[Test]
    #[TestWith([2, false])]
    #[TestWith([2, true])]
    #[TestWith([1, true])]
    #[TestWith([2, false, true])]
    public function failedArchiveMoveRollsBackAnyMovesThatTookEffect(
        int $failOn,
        bool $commitBeforeFailure,
        bool $unrelatedDestination = false
    ): void
    {
        $prior = $this->backupPaths('prior');
        file_put_contents((string)$prior->getDbBackupFileCompressed(), 'prior-db');
        file_put_contents((string)$prior->getAppBackupFileCompressed(), 'prior-app');
        $configData = (new ConfigData())->setDbName('synthetic')->setBackupHash('prior');
        $config = $this->createMock(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);
        $config->expects(self::never())->method('save');
        $fileSystem = $this->createMock(FileSystemService::class);
        $i = 0;
        $fileSystem->expects(self::exactly($failOn))->method('move')
            ->willReturnCallback(static function (string $source, string $destination) use (&$i, $failOn, $commitBeforeFailure, $unrelatedDestination): bool {
                if (++$i !== $failOn) {
                    return rename($source, $destination);
                }
                if ($commitBeforeFailure) {
                    self::assertTrue(rename($source, $destination));
                } elseif ($unrelatedDestination) {
                    file_put_contents($destination, 'unrelated archive');
                }

                return false;
            });
        $files = $this->backupPaths('replacement');
        $backup = $this->buildPublishingBackup($config, $files, $fileSystem);
        try {
            $backup->doBackup($this->tempDir, APP_PATH);
            self::fail('Expected publication to fail');
        } catch (ServiceException $e) {
            self::assertSame('Unable to publish backup archive', $e->getPrevious()?->getMessage());
        }

        self::assertSame('prior-db', file_get_contents((string)$prior->getDbBackupFileCompressed()));
        self::assertSame('prior-app', file_get_contents((string)$prior->getAppBackupFileCompressed()));
        self::assertSame('prior', $configData->getBackupHash());
        $expected = [
            '.', '..', '.syspass-backup.lock',
            basename((string)$prior->getAppBackupFileCompressed()),
            basename((string)$prior->getDbBackupFileCompressed()),
        ];
        if ($unrelatedDestination) {
            $unrelated = (string)$files->getAppBackupFileCompressed();
            self::assertSame('unrelated archive', file_get_contents($unrelated));
            $expected[] = basename($unrelated);
        }
        self::assertEqualsCanonicalizing($expected, scandir($this->tempDir));
    }

    private function backupPaths(string $hash): BackupFiles
    {
        return new BackupFiles(
            new BackupFileDto(BackupType::app, $hash, $this->tempDir, 'tar'),
            new BackupFileDto(BackupType::db, $hash, $this->tempDir, 'sql'),
        );
    }

    private function buildPublishingBackup(ConfigFileService $config, BackupFiles $files, FileSystemService $fileSystem): BackupFile
    {
        $db = $this->createStub(DatabaseInterface::class);
        $db->method('withReadSnapshot')->willReturnCallback(static fn(callable $read) => $read());
        $db->method('doFetchWithOptions')->willReturnCallback(static function (QueryDataInterface $query): Generator {
            if (preg_match('/^SHOW CREATE TABLE `([^`]+)`$/', $query->getQuery()->getStatement(), $matches) !== 1) {
                return;
            }
            $name = $matches[1];
            yield str_ends_with($name, '_v')
                ? ['Create View' => "CREATE VIEW `$name` AS SELECT 1"]
                : ['Create Table' => "CREATE TABLE `$name` (`id` int)"];
        });

        return new BackupFile($config, $this->eventDispatcherStub, $this->context, $db,
            $this->createStub(DatabaseUtilInterface::class), new FileHandlerFactory(),
            $this->publishingArchiveFactory(), $files, new QueryFactoryAdapter(), $fileSystem);
    }

    private function publishingArchiveFactory(): ArchiveHandlerFactoryInterface
    {
        $factory = $this->createStub(ArchiveHandlerFactoryInterface::class);
        $factory->method('create')->willReturnCallback(function (string $path): ArchiveHandlerInterface {
            $db = str_ends_with($path, '.sql');
            $handler = $this->createStub(ArchiveHandlerInterface::class);
            $handler->method($db ? 'compressFile' : 'compressDirectory')
                ->willReturnCallback(static function () use ($path, $db): string {
                    $file = $db ? substr($path, 0, -4) . '.tar.gz' : $path . '.gz';
                    file_put_contents($file, 'synthetic archive');

                    return $file;
                });

            return $handler;
        });

        return $factory;
    }

    private function archiveFactory(ArchiveHandlerInterface $database, ArchiveHandlerInterface $application): ArchiveHandlerFactoryInterface
    {
        $factory = $this->createStub(ArchiveHandlerFactoryInterface::class);
        $factory->method('create')->willReturnCallback(
            static fn(string $file) => str_ends_with($file, '.sql') ? $database : $application
        );

        return $factory;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
