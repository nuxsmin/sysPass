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

namespace SP\Tests\Domain\Config\Services;

use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Context\ContextException;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Services\ConfigFile;
use SP\Domain\Core\Exceptions\ConfigException;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Domain\Storage\Ports\XmlFileStorageService;
use SP\Domain\Core\Exceptions\FileException;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\File\XmlFileStorage;
use SP\Tests\UnitaryTestCase;

/**
 * Class ConfigFileTest
 *
 */
#[Group('unitary')]
class ConfigFileTest extends UnitaryTestCase
{
    private XmlFileStorageService|MockObject $fileStorageService;
    private FileCacheService|MockObject      $fileCacheService;

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithProvided()
    {
        $this->fileCacheService
            ->expects(self::never())
            ->method('exists');

        $this->fileStorageService
            ->expects(self::never())
            ->method('getFileTime');

        $this->fileStorageService
            ->expects(self::never())
            ->method('save');

        $this->fileCacheService
            ->expects(self::never())
            ->method('save');

        $attributes = [
            ConfigDataInterface::CONFIG_HASH => self::$faker->sha1(),
            ConfigDataInterface::LOG_EVENTS => self::$faker->boolean(),
            ConfigDataInterface::CONFIG_DATE => self::$faker->unixTime()
        ];

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context,
            new ConfigData($attributes)
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithCache()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::once())
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willReturn(false);

        $this->fileCacheService
            ->expects(self::once())
            ->method('loadWith')
            ->with(ConfigData::class)
            ->willReturn($this->config->getConfigData());

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithCacheAndNoAttributes()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::once())
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willReturn(false);

        $this->fileCacheService
            ->expects(self::once())
            ->method('loadWith')
            ->with(ConfigData::class)
            ->willReturn(new ConfigData());

        $this->fileCacheService
            ->expects(self::once())
            ->method('delete');

        $this->ensureConfigFileIsUsed();

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @return void
     */
    private function ensureConfigFileIsUsed(): void
    {
        $configData = new ConfigData();

        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->with('config')
            ->willReturn($configData->getAttributes());

        $this->fileCacheService
            ->expects(self::once())
            ->method('save')
            ->with($configData);
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testInitializeWithUnreadableCacheFallsBackToFile(bool $cacheDeleteFails): void
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::once())
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willReturn(false);

        $this->fileCacheService
            ->expects(self::once())
            ->method('loadWith')
            ->with(ConfigData::class)
            ->willThrowException(InvalidClassException::error('test'));

        $delete = $this->fileCacheService
            ->expects(self::once())
            ->method('delete');

        if ($cacheDeleteFails) {
            $delete->willThrowException(FileException::error('Unable to delete unreadable cache'));
        }

        $storedFilter = '(&amp;(objectClass=person)(uid=alice))';
        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->with('config')
            ->willReturn([ConfigDataInterface::LDAP_FILTER_USER_OBJECT => $storedFilter]);

        $this->fileCacheService
            ->expects(self::once())
            ->method('save')
            ->with(new ConfigData([ConfigDataInterface::LDAP_FILTER_USER_OBJECT => $storedFilter]));

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );

        self::assertSame(
            '(&(objectClass=person)(uid=alice))',
            $configFile->getConfigData()->getLdapFilterUserObject()
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithExistingFile()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(false);

        $this->ensureConfigFileIsUsed();

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithGenerateNewConfig()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(false);

        $this->fileStorageService
            ->expects(self::never())
            ->method('getFileTime');

        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->with('config')
            ->willThrowException(FileException::error('test'));

        $this->fileStorageService
            ->expects(self::once())
            ->method('save')
            ->with(self::isArray(), 'config');

        $this->fileCacheService
            ->expects(self::once())
            ->method('save')
            ->with(self::anything());

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithExceptionFromCache()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::once())
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willReturn(false);

        $this->fileCacheService
            ->expects(self::once())
            ->method('loadWith')
            ->with(ConfigData::class)
            ->willThrowException(FileException::error('test'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('test');

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithExceptionFromCacheExpired()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::exactly(1))
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willThrowException(FileException::error('test'));

        $this->fileCacheService
            ->expects(self::never())
            ->method('loadWith');

        $this->ensureConfigFileIsUsed();

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithExceptionCacheDelete()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        $time = time();

        $this->fileStorageService
            ->expects(self::once())
            ->method('getFileTime')
            ->willReturn($time);

        $this->fileCacheService
            ->expects(self::once())
            ->method('isExpiredDate')
            ->with($time)
            ->willReturn(false);

        $this->fileCacheService
            ->expects(self::once())
            ->method('loadWith')
            ->with(ConfigData::class)
            ->willReturn(new ConfigData());

        $this->fileCacheService
            ->expects(self::once())
            ->method('delete')
            ->willThrowException(FileException::error('test'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('test');

        new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );
    }

    /**
     * @throws ConfigException
     * @throws Exception
     * @throws FileException
     */
    #[Test]
    public function testSave()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(false);

        $this->fileStorageService
            ->expects(self::never())
            ->method('getFileTime');

        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->willThrowException(FileException::error('test'));

        $configData = $this->createMock(ConfigDataInterface::class);

        $this->fileStorageService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(self::isArray(), 'config');

        $this->fileCacheService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(self::anything());

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );

        $configData->expects(self::once())
                   ->method('setConfigDate');
        $configData->expects(self::once())
                   ->method('setConfigSaver');
        $configData->expects(self::once())
                   ->method('setConfigHash');
        $configData->expects(self::once())
                   ->method('getAttributes')
                   ->willReturn([]);

        $configFile->save($configData);

        $this->assertEquals($configData, $configFile->getConfigData());
    }

    /**
     * @throws ConfigException
     * @throws Exception
     * @throws FileException
     */
    #[Test]
    public function testSaveWithoutCommit()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(false);

        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->willThrowException(FileException::error('test'));

        $configData = $this->createMock(ConfigDataInterface::class);

        $this->fileStorageService
            ->expects(self::exactly(1))
            ->method('save')
            ->with(self::isArray(), 'config');

        $this->fileCacheService
            ->expects(self::exactly(1))
            ->method('save')
            ->with(self::anything());

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );

        $configData->expects(self::once())
                   ->method('setConfigDate');
        $configData->expects(self::once())
                   ->method('setConfigSaver');
        $configData->expects(self::once())
                   ->method('setConfigHash');
        $configData->expects(self::never())
                   ->method('getAttributes');

        $configFile->save($configData, false);

        $this->assertEquals($configData, $configFile->getConfigData());
    }

    /**
     * @throws ConfigException
     * @throws Exception
     * @throws FileException
     * @throws EnvironmentIsBrokenException
     */
    #[Test]
    public function testGenerateUpgradeKey()
    {
        $this->fileCacheService
            ->expects(self::once())
            ->method('exists')
            ->willReturn(false);

        $this->fileStorageService
            ->expects(self::once())
            ->method('load')
            ->willThrowException(FileException::error('test'));

        $this->fileStorageService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(self::isArray(), 'config');

        $this->fileCacheService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(self::anything());

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );

        $configFile->generateUpgradeKey();

        $this->assertNotEmpty($configFile->getConfigData()->getUpgradeKey());
    }

    /**
     * @throws ConfigException
     * @throws Exception
     * @throws FileException
     * @throws EnvironmentIsBrokenException
     */
    #[Test]
    public function testGenerateUpgradeKeyWithExistingKey()
    {
        $configData = $this->createMock(ConfigDataInterface::class);
        $configData->expects(self::once())
                   ->method('getUpgradeKey')
                   ->willReturn(self::$faker->sha1());

        $configData->expects(self::never())
                   ->method('setUpgradeKey');

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context,
            $configData
        );

        $configFile->generateUpgradeKey();
    }

    /**
     * @throws ConfigException
     * @throws Exception
     */
    #[Test]
    public function testReload()
    {
        $this->fileCacheService
            ->expects(self::exactly(2))
            ->method('exists')
            ->willReturn(false);

        $this->fileStorageService
            ->expects(self::never())
            ->method('getFileTime');

        $attributes = [
            ConfigDataInterface::CONFIG_VERSION => self::$faker->colorName(),
            ConfigDataInterface::INSTALLED => self::$faker->boolean(),
            ConfigDataInterface::CONFIG_DATE => self::$faker->unixTime()
        ];

        $configData = new ConfigData($attributes);

        $this->fileStorageService
            ->expects(self::exactly(2))
            ->method('load')
            ->with('config')
            ->willReturn($attributes);

        $this->fileCacheService
            ->expects(self::exactly(2))
            ->method('save')
            ->with($configData);

        $configFile = new ConfigFile(
            $this->fileStorageService,
            $this->fileCacheService,
            $this->context
        );

        $configFile->reload();
    }

    #[Test]
    public function testFreshInstallBasicAuthFlagsRoundTripThroughXmlStorage(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'sp_config_');
        self::assertNotFalse($tempFile);

        try {
            $cacheMiss = $this->createStub(FileCacheService::class);
            $cacheMiss->method('exists')->willReturn(false);

            $configData = (new ConfigData())
                ->setInstalled(true)
                ->setPasswordSalt(str_repeat('a', 32))
                ->setAuthBasicEnabled(false)
                ->setAuthBasicAutoLoginEnabled(false);

            $storageForSave = new XmlFileStorage(new FileHandler($tempFile, 'c+'));
            $configFile = new ConfigFile($storageForSave, $cacheMiss, $this->context, $configData);
            $configFile->save($configData);

            unset($configFile, $storageForSave);
            clearstatcache(true, $tempFile);

            $xml = file_get_contents($tempFile);
            self::assertIsString($xml);
            self::assertStringContainsString('<authBasicEnabled></authBasicEnabled>', $xml);
            self::assertStringContainsString('<authBasicAutoLoginEnabled></authBasicAutoLoginEnabled>', $xml);

            $storageForLoad = new XmlFileStorage(new FileHandler($tempFile, 'r'));
            $reloadedConfig = new ConfigFile($storageForLoad, $cacheMiss, $this->context);
            $reloadedData = $reloadedConfig->getConfigData();

            $this->assertFalse($reloadedData->isAuthBasicEnabled());
            $this->assertFalse($reloadedData->isAuthBasicAutoLoginEnabled());
        } finally {
            @unlink($tempFile);
        }
    }

    #[Test]
    public function testLocalUserDefaultsAcceptOnlyExplicitPositiveIds(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'sp_config_onboarding_');
        self::assertNotFalse($tempFile);

        try {
            file_put_contents(
                $tempFile,
                '<config><installed>1</installed><localUserDefaultGroup>7</localUserDefaultGroup>'
                . '<localUserDefaultProfile>1invalid</localUserDefaultProfile></config>'
            );
            $cacheMiss = $this->createStub(FileCacheService::class);
            $cacheMiss->method('exists')->willReturn(false);
            $storage = new XmlFileStorage(new FileHandler($tempFile, 'r'));
            $data = (new ConfigFile($storage, $cacheMiss, $this->context))->getConfigData();
            self::assertSame(7, $data->getLocalUserDefaultGroup());
            self::assertNull($data->getLocalUserDefaultProfile());
        } finally {
            unlink($tempFile);
        }
    }

    #[Test]
    public function testLegacyXmlOmittingBasicAuthFlagsPreservesDefaultEnabledBehavior(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'sp_config_legacy_');
        self::assertNotFalse($tempFile);

        try {
            file_put_contents(
                $tempFile,
                "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<config><installed>1</installed></config>\n"
            );

            $cacheMiss = $this->createStub(FileCacheService::class);
            $cacheMiss->method('exists')->willReturn(false);

            $storageForLoad = new XmlFileStorage(new FileHandler($tempFile, 'r'));
            $reloadedConfig = new ConfigFile($storageForLoad, $cacheMiss, $this->context);
            $reloadedData = $reloadedConfig->getConfigData();

            $this->assertTrue($reloadedData->isInstalled());
            $this->assertTrue($reloadedData->isAuthBasicEnabled());
            $this->assertTrue($reloadedData->isAuthBasicAutoLoginEnabled());
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * @throws Exception
     * @throws ContextException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fileStorageService = $this->createMock(XmlFileStorageService::class);
        $this->fileCacheService = $this->createMock(FileCacheService::class);
    }
}
