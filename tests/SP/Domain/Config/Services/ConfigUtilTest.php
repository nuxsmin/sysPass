<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\Config\Services;

use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamWrapper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Environment;
use SP\Domain\Config\Services\ConfigUtil;
use SP\Domain\Core\Exceptions\ConfigException;

#[Group('unitary')]
final class ConfigUtilTest extends TestCase
{
    private const DIRECTORY = 'config-util-test';
    private string|false $originalConfigPath;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConfigPath = getenv('CONFIG_PATH');
        $this->path = vfsStreamWrapper::getRoot()->url() . '/' . self::DIRECTORY;
        putenv('CONFIG_PATH=' . $this->path);
    }

    protected function tearDown(): void
    {
        vfsStreamWrapper::getRoot()->removeChild(self::DIRECTORY);
        putenv($this->originalConfigPath === false ? 'CONFIG_PATH' : 'CONFIG_PATH=' . $this->originalConfigPath);
        clearstatcache();

        parent::tearDown();
    }

    #[Test]
    public function rejectsMissingConfigurationDirectory(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("'/app/config' directory does not exist.");

        ConfigUtil::checkConfigDir();
    }

    #[Test]
    public function rejectsUnwritableConfigurationDirectory(): void
    {
        vfsStream::newDirectory(self::DIRECTORY, 0550)->at(vfsStreamWrapper::getRoot());

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("Unable to write into '/app/config' directory");

        ConfigUtil::checkConfigDir();
    }

    #[Test]
    public function restrictsPermissionsOnWritableConfigurationDirectory(): void
    {
        if (Environment::checkIsWindows()) {
            self::markTestSkipped('Unix configuration directory permissions apply on non-Windows systems.');
        }

        vfsStream::newDirectory(self::DIRECTORY, 0775)->at(vfsStreamWrapper::getRoot());

        ConfigUtil::checkConfigDir();

        clearstatcache(true, $this->path);
        self::assertSame(0750, fileperms($this->path) & 0777);
    }
}
