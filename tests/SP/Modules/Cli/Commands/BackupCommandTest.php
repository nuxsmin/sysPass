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

namespace SP\Tests\Modules\Cli\Commands;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use SP\Core\Bootstrap\AppPathsAdapter;
use SP\Core\Bootstrap\PathsContext;
use SP\Domain\Core\Ports\AppPaths;
use SP\Domain\Core\Exceptions\FileNotFoundException;
use SP\Modules\Cli\Commands\BackupCommand;
use SP\Core\Bootstrap\Path;
use SP\Tests\Modules\Cli\CliTestCase;

use function SP\Tests\recreateDir;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 *
 */
#[Group('integration')]
class BackupCommandTest extends CliTestCase
{
    /**
     * @var string
     */
    protected static string $currentConfig;
    /**
     * @var string[]
     */
    protected static array $commandInputData = [];

    private string $backupPath;
    private string $applicationPath;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[Test]
    public function testBackupFails(): void
    {
        $inputData = ['--path' => '/non/existant/path'];

        $commandTester = $this->executeCommandTest(
            BackupCommand::class,
            $inputData
        );

        // the output of the command in the console
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Unable to create the backups directory', $output);
    }

    /**
     * @throws DependencyException
     * @throws FileNotFoundException
     * @throws NotFoundException
     */
    #[Test]
    public function testBackupIsSuccessful(): void
    {
        $this->setupDatabase();

        $commandTester = $this->executeCommandTest(
            BackupCommand::class,
            self::$commandInputData
        );

        // the output of the command in the console
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Application and database backup completed successfully', $output);

        $this->checkBackupFilesAreCreated();

        // Recreate cache directory to avoid unwanted behavior
        recreateDir(CACHE_PATH);
    }

    private function checkBackupFilesAreCreated(): void
    {
        $appArchives = glob($this->backupPath . '/sysPass_app-*.tar.gz') ?: [];
        $dbArchives = glob($this->backupPath . '/sysPass_db-*.tar.gz') ?: [];
        self::assertCount(1, $appArchives);
        self::assertCount(1, $dbArchives);

        $appName = basename($appArchives[0]);
        self::assertSame(str_replace('sysPass_app-', 'sysPass_db-', $appName), basename($dbArchives[0]));
        foreach (array_merge($appArchives, $dbArchives) as $file) {
            self::assertSame(0600, fileperms($file) & 0777);
        }
        self::assertSame([], glob($this->backupPath . '/sysPass_*.sql') ?: []);
        self::assertSame([], glob($this->backupPath . '/.syspass-backup-*') ?: []);
    }

    /**
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[Test]
    public function testBackupFromEnvironmentVarIsAbort(): void
    {
        putenv(sprintf('%s=%s',
                BackupCommand::$envVarsMapping['path'],
                '/non/existant/path')
        );

        $commandTester = $this->executeCommandTest(
            BackupCommand::class,
            null,
            false
        );

        // the output of the command in the console
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Unable to create the backups directory', $output);
    }

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws FileNotFoundException
     */
    #[Test]
    public function testBackupFromEnvironmentVarIsSuccessful(): void
    {
        $this->setEnvironmentVariables();

        $commandTester = $this->executeCommandTest(
            BackupCommand::class,
            null,
            false
        );

        // the output of the command in the console
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Application and database backup completed successfully', $output);

        $this->checkBackupFilesAreCreated();

        // Recreate cache directory to avoid unwanted behavior
        recreateDir(CACHE_PATH);
    }

    private function setEnvironmentVariables(): void
    {
        putenv(sprintf('%s=%s',
                BackupCommand::$envVarsMapping['path'],
                self::$dic->get(PathsContext::class)[Path::BACKUP])
        );
    }

    protected function setUp(): void
    {
        $this->unsetEnvironmentVariables();

        parent::setUp();

        self::buildContainer();

        $this->backupPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'backup_cmd_' . uniqid('', true);
        $this->applicationPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'app_cmd_' . uniqid('', true);

        mkdir($this->backupPath);
        mkdir($this->applicationPath);
        file_put_contents($this->applicationPath . DIRECTORY_SEPARATOR . 'config.xml', 'test');

        $pathsContext = $this->buildPathsContext();

        if (self::$dic instanceof Container) {
            self::$dic->set(PathsContext::class, $pathsContext);
            self::$dic->set(AppPaths::class, new AppPathsAdapter($pathsContext));
        }
    }

    protected function tearDown(): void
    {
        $this->unsetEnvironmentVariables();
        $this->deleteDirectory($this->backupPath);
        $this->deleteDirectory($this->applicationPath);

        parent::tearDown();
    }

    private function buildPathsContext(): PathsContext
    {
        $current = self::$dic->get(PathsContext::class);
        $pathsContext = new PathsContext();

        foreach (Path::cases() as $path) {
            if ($path === Path::APP
                || $path === Path::BACKUP
                || !$current->offsetExists($path)
            ) {
                continue;
            }

            $pathsContext->addPath($path, $current[$path]);
        }

        $pathsContext->addPath(Path::APP, $this->applicationPath);
        $pathsContext->addPath(Path::BACKUP, $this->backupPath);

        return $pathsContext;
    }

    private function deleteDirectory(string $directory): void
    {
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            is_dir($file) ? $this->deleteDirectory($file) : @unlink($file);
        }

        @rmdir($directory);
    }

    private function unsetEnvironmentVariables(): void
    {
        foreach (BackupCommand::$envVarsMapping as $envVar) {
            putenv($envVar);
        }
    }
}
