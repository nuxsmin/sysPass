<?php

declare(strict_types=1);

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

namespace SP\Domain\Export\Services;

use Exception;
use PDO;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Dtos\DatabaseTables;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Database\Ports\DatabaseUtilInterface;
use SP\Domain\Database\Ports\QueryFactoryInterface;
use SP\Domain\Export\Dtos\BackupFiles;
use SP\Domain\Export\Ports\BackupFileService;
use SP\Domain\File\Ports\ArchiveHandlerFactoryInterface;
use SP\Domain\File\Ports\FileHandlerFactoryInterface;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\File\Ports\FileSystemService;
use SP\Domain\Core\Exceptions\FileException;
use Throwable;

use function SP\__u;

/**
 * Class BackupFile
 */
final class BackupFile extends Service implements BackupFileService
{
    public const         BACKUP_INCLUDE_REGEX = /** @lang RegExp */
        '#^(?:[A-Z]:)?(?:/(?!(\.git|backup|cache|temp|vendor|tests|\.syspass-backup-))[^/]+)+/'
        . '(?!(?:' . AppInfoInterface::APP_NAME . '_(?:db|app)-|' . AppInfoInterface::APP_NAME . '[^/]*\.sql$|\.syspass-backup\.lock$))'
        . '[^/]+\.\w+$#Di';

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly DatabaseInterface              $database,
        private readonly DatabaseUtilInterface          $databaseUtil,
        private readonly FileHandlerFactoryInterface    $fileHandlerFactory,
        private readonly ArchiveHandlerFactoryInterface $archiveHandlerFactory,
        private readonly BackupFiles                    $backupFiles,
        private readonly QueryFactoryInterface          $queryFactory,
        private readonly FileSystemService              $fileSystem
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * Realizar backup de la BBDD y aplicación.
     *
     * @throws ServiceException
     */
    public function doBackup(string $backupPath, string $applicationPath, bool $publishForWeb = true): BackupFiles
    {
        set_time_limit(0);

        $backupPath = $this->resolveBackupPath($backupPath);

        $files = $this->backupFiles->withPath($backupPath);
        $stagePath = $backupPath . DIRECTORY_SEPARATOR . '.syspass-backup-' . bin2hex(random_bytes(16));
        $stageCreated = false;
        $lock = $this->acquireBackupLock($backupPath);

        try {
            $dbArchive = (string)$files->getDbBackupFileCompressed();
            $appArchive = (string)$files->getAppBackupFileCompressed();
            if (file_exists($dbArchive) || is_link($dbArchive) || file_exists($appArchive) || is_link($appArchive)) {
                $files = $files->withHash(BackupFiles::buildHash());
            }
            $staged = $files->withPath($stagePath);
            $this->eventDispatcher->notify(
                'run.backup.start',
                new Event($this, EventMessage::build()->addDescription(__u('Make Backup')))
            );

            $configData = $this->config->getConfigData();

            $previousUmask = umask(0077);
            try {
                if (!@mkdir($stagePath, 0700)) {
                    throw ServiceException::error('Unable to create private backup staging directory');
                }
                $stageCreated = true;
                $this->backupTables($configData->getDbName(), $staged);
                $this->backupApp($applicationPath, $staged);
            } finally {
                umask($previousUmask);
            }

            $this->publishArchives($staged, $files);

            // Only publish a Web download reference from a Web-capable caller at the configured path.
            $configuredPath = realpath(dirname((string)$this->backupFiles->getDbBackupFile())) === $backupPath;
            $previousWebHash = null;
            if ($configuredPath) {
                if ($publishForWeb) {
                    // A save failure can occur after the config file was written. Keep both complete pairs.
                    $this->config->save($configData->setBackupHash($files->getHash()));
                } else {
                    try {
                        $previousWebHash = $this->config->getPersistedBackupHash();
                    } catch (Throwable $e) {
                        // Without the persisted reference, pruning could remove the current Web pair.
                        $this->eventDispatcher->notify('exception', new Event($e));

                        return $files;
                    }
                }
            }
            $this->deleteOldBackups($backupPath, $files, $previousWebHash);

            return $files;
        } catch (Exception $e) {
            $this->eventDispatcher->notify('exception', new Event($e));

            throw ServiceException::error(
                __u('Error while doing the backup'),
                __u('Please check out the event log for more details'),
                $e->getCode(),
                $e
            );
        } finally {
            if ($stageCreated) {
                $this->removeStagedFiles($stagePath);
            }
            fclose($lock);
        }
    }

    private function publishArchives(BackupFiles $staged, BackupFiles $files): void
    {
        $archives = [
            (string)$staged->getDbBackupFileCompressed() => (string)$files->getDbBackupFileCompressed(),
            (string)$staged->getAppBackupFileCompressed() => (string)$files->getAppBackupFileCompressed(),
        ];
        $identities = [];
        foreach ($archives as $source => $destination) {
            if (!is_file($source) || !@chmod($source, 0600) || file_exists($destination) || is_link($destination)) {
                throw ServiceException::error('Unable to prepare private backup archives for publication');
            }
            $identity = @lstat($source);
            if ($identity === false) {
                throw ServiceException::error('Unable to identify staged backup archive');
            }
            $identities[$destination] = $identity;
        }

        $attempted = [];
        try {
            foreach ($archives as $source => $destination) {
                // NFS can commit a rename and still report failure to the caller.
                $attempted[] = $destination;
                if (!$this->fileSystem->move($source, $destination)) {
                    throw ServiceException::error('Unable to publish backup archive');
                }
            }
        } catch (Throwable $e) {
            foreach ($attempted as $destination) {
                clearstatcache(true, $destination);
                $published = @lstat($destination);
                $stagedIdentity = $identities[$destination];
                if ($published !== false && $published['dev'] === $stagedIdentity['dev'] && $published['ino'] === $stagedIdentity['ino']) {
                    @unlink($destination);
                }
            }
            throw $e;
        }
    }

    private function removeStagedFiles(string $stagePath): void
    {
        foreach (@scandir($stagePath) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($stagePath . DIRECTORY_SEPARATOR . $name);
            }
        }
        @rmdir($stagePath);
    }

    /** @return resource */
    private function acquireBackupLock(string $directory)
    {
        $path = $directory . DIRECTORY_SEPARATOR . '.syspass-backup.lock';
        // An exclusive flock on Linux NFS needs a writable descriptor.
        $previousUmask = umask(0007);
        try {
            $lock = @fopen($path, 'x+b');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            // Local filesystems can also lock a readable legacy file.
            $lock = @fopen($path, 'r+b') ?: @fopen($path, 'rb');
        }
        if ($lock === false) {
            throw ServiceException::error('Unable to open the backup lock');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw ServiceException::error('Unable to acquire the backup lock');
        }

        return $lock;
    }

    /**
     * Canonicalize the backup root so every later operation uses the resolved
     * directory instead of a possibly relative or symlinked path.
     *
     * @throws ServiceException
     */
    private function resolveBackupPath(string $backupPath): string
    {
        if ($backupPath === '') {
            throw ServiceException::error('Unable to create the backups directory');
        }

        if (!is_dir($backupPath) && !mkdir($backupPath, 0755, true) && !is_dir($backupPath)) {
            throw ServiceException::error('Unable to create the backups directory');
        }

        $canonicalPath = realpath($backupPath);

        if ($canonicalPath === false || !is_dir($canonicalPath)) {
            throw ServiceException::error('Unable to create the backups directory');
        }

        return rtrim($canonicalPath, DIRECTORY_SEPARATOR) ?: DIRECTORY_SEPARATOR;
    }

    /**
     * Eliminar las copias de seguridad anteriores
     */
    private function deleteOldBackups(string $backupPath, BackupFiles $files, ?string $previousWebHash): void
    {
        $currentFiles = [
            basename((string)$files->getAppBackupFile()),
            basename((string)$files->getDbBackupFile()),
            basename((string)$files->getAppBackupFileCompressed()),
            basename((string)$files->getDbBackupFileCompressed()),
        ];

        if ($previousWebHash !== null && $previousWebHash !== '') {
            $webFiles = $files->withHash($previousWebHash);
            $currentFiles[] = basename((string)$webFiles->getAppBackupFileCompressed());
            $currentFiles[] = basename((string)$webFiles->getDbBackupFileCompressed());
        }

        $patterns = [
            AppInfoInterface::APP_NAME . '_db-*',
            AppInfoInterface::APP_NAME . '_app-*',
            AppInfoInterface::APP_NAME . '*.sql',
        ];

        foreach (scandir($backupPath) ?: [] as $name) {
            if (in_array($name, $currentFiles, true)) {
                continue;
            }
            $file = $backupPath . DIRECTORY_SEPARATOR . $name;
            foreach ($patterns as $pattern) {
                if (fnmatch($pattern, $name) && $this->isContainedIn($file, $backupPath)) {
                    @unlink($file);
                    break;
                }
            }
        }
    }

    /**
     * Check that a path resolves to a location under the canonical backup root.
     */
    private function isContainedIn(string $path, string $backupPath): bool
    {
        $canonicalPath = realpath($path);

        if ($canonicalPath === false) {
            return false;
        }

        return str_starts_with(
            $canonicalPath,
            rtrim($backupPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        );
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    private function backupTables(string $dbName, BackupFiles $files): void
    {
        $this->eventDispatcher->notify(
            'run.backup.process',
            new Event(
                $this,
                EventMessage::build()->addDescription(__u('Copying database'))
            )
        );

        $dbPath = (string)$files->getDbBackupFile();
        $dbBackupFile = $this->fileHandlerFactory->create($dbPath, 'wb+');
        $sqlOut = [
            '-- ',
            sprintf('-- sysPass DB dump generated on %s (START)', time()),
            '-- ',
            '-- Please, do not alter this file, it could break your DB',
            '-- ',
            'SET AUTOCOMMIT = 0;',
            'SET FOREIGN_KEY_CHECKS = 0;',
            'SET UNIQUE_CHECKS = 0;',
            '-- ',
            sprintf('CREATE DATABASE IF NOT EXISTS `%s`;', $dbName),
            '',
            sprintf('USE `%s`;', $dbName),
            ''
        ];

        $dbBackupFile->write(implode(PHP_EOL, $sqlOut));

        $this->database->withReadSnapshot(function () use ($dbBackupFile): void {
            $this->writeDatabaseSnapshot($dbBackupFile);
        });

        $sqlOut = [
            '-- ',
            'SET AUTOCOMMIT = 1;',
            'SET FOREIGN_KEY_CHECKS = 1;',
            'SET UNIQUE_CHECKS = 1;',
            '-- ',
            sprintf('-- sysPass DB dump generated on %s (END)', time()),
            '-- ',
            '-- Please, do not alter this file, it could break your DB',
            '-- '
        ];

        $dbBackupFile->write(implode(PHP_EOL, $sqlOut));

        $this->archiveHandlerFactory->create($dbPath)->compressFile($dbBackupFile->getFile());
        $dbBackupFile->delete();
    }

    private function writeDatabaseSnapshot(FileHandlerInterface $dbBackupFile): void
    {
        $tables = $this->getTables();
        $views = $this->getViews();

        foreach ($tables as $table) {
            $sqlOut = [
                '-- ',
                sprintf('-- Table %s', strtoupper($table)),
                '-- ',
                sprintf('DROP TABLE IF EXISTS `%s`;', $table),
                sprintf('%s;', $this->getSchemaDefinition($table, 'Create Table')),
                ''
            ];

            $dbBackupFile->write(implode(PHP_EOL, $sqlOut));
        }

        foreach ($views as $view) {
            $sqlOut = [
                '-- ',
                sprintf('-- View %s', strtoupper($view)),
                '-- ',
                sprintf('DROP VIEW IF EXISTS `%s`;', $view),
                sprintf('%s;', $this->getSchemaDefinition($view, 'Create View')),
                ''
            ];

            $dbBackupFile->write(implode(PHP_EOL, $sqlOut));
        }

        // Save tables' values
        foreach ($tables as $table) {
            $query = $this->queryFactory->buildQuery(sprintf('SELECT * FROM `%s`', $table), []);

            // Get table records
            $rows = $this->database->doFetchWithOptions(
                $this->queryFactory->buildQueryData($query),
                [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL],
                PDO::FETCH_NUM,
                false
            );

            foreach ($rows as $row) {
                $values = array_map(
                    function (mixed $value) {
                        if (is_numeric($value)) {
                            return $value;
                        }

                        return $value === null ? 'NULL' : $this->databaseUtil->escape((string)$value);
                    },
                    $row
                );

                $dbBackupFile->write(
                    sprintf('INSERT INTO `%s` VALUES(%s);' . PHP_EOL, $table, implode(',', $values))
                );
            }
        }
    }

    /**
     * @return array|string[]
     */
    private function getTables(): array
    {
        return array_filter(DatabaseTables::TABLES, static fn(string $t) => strrpos($t, '_v') === false);
    }

    /**
     * @return array|string[]
     */
    private function getViews(): array
    {
        return array_filter(DatabaseTables::TABLES, static fn(string $t) => strrpos($t, '_v') !== false);
    }

    /**
     * Fetch the CREATE statement for a table or view.
     *
     * SHOW CREATE TABLE is not a SELECT, so it must be fetched through
     * doFetchWithOptions() instead of runQuery().
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    private function getSchemaDefinition(string $object, string $column): string
    {
        $query = $this->queryFactory->buildQuery(sprintf('SHOW CREATE TABLE `%s`', $object), []);

        foreach ($this->database->doFetchWithOptions(
            $this->queryFactory->buildQueryData($query),
            [],
            PDO::FETCH_ASSOC
        ) as $row) {
            if (isset($row[$column])) {
                return (string)$row[$column];
            }

            break;
        }

        throw ServiceException::error(sprintf(__u('Unable to get the schema of %s'), $object));
    }

    /**
     * Realizar un backup de la aplicación y comprimirlo.
     *
     * @param string $directory
     * @throws FileException
     */
    private function backupApp(string $directory, BackupFiles $files): void
    {
        $this->eventDispatcher->notify(
            'run.backup.process',
            new Event($this, EventMessage::build()->addDescription(__u('Copying application')))
        );

        $this->archiveHandlerFactory->create((string)$files->getAppBackupFile())
            ->compressDirectory($directory, self::BACKUP_INCLUDE_REGEX);
    }
}
