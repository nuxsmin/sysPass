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

namespace SP\Tests\Domain\Upgrade\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Core\Bootstrap\Path;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Totp\Ports\TotpEnrollmentSchema;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Domain\Upgrade\Services\UpgradeException;
use SP\Tests\UnitaryTestCase;

/**
 * Class UpgradeDatabaseTest
 */
#[Group('unitary')]
class UpgradeDatabaseTest extends UnitaryTestCase
{
    private UpgradeDatabase $upgradeDatabase;
    private DatabaseInterface|MockObject $database;

    /**
     * @throws Exception
     * @throws UpgradeException
     */
    #[Test]
    public function testUpgrade(): void
    {
        $configData = $this->createMock(ConfigDataInterface::class);

        $this->database->expects($this->exactly(5))
                       ->method('runQueryRaw')
                       ->with(
                           ...
                           self::withConsecutive(
                               ['alter table CustomFieldData drop column id'],
                               ['alter table CustomFieldData add primary key (moduleId, itemId, definitionId)'],
                               ['alter table CustomFieldData drop foreign key fk_CustomFieldData_definitionId'],
                               ['alter table CustomFieldData add constraint fk_CustomFieldData_definitionId foreign key (definitionId) references CustomFieldDefinition (id) on delete cascade'],
                               ['alter table AuthToken add column expireDate int(10) unsigned DEFAULT NULL']
                           )
                       );

        $configData->expects($this->once())
                   ->method('setDatabaseVersion')
                   ->with('400.24210101');

        $this->upgradeDatabase->apply('400.24210101', $configData);
    }

    #[Test]
    public function completedDatabaseStageIsSkippedWhenApplicationVersionLags(): void
    {
        $configData = $this->createMock(ConfigDataInterface::class);
        $configData->method('getDatabaseVersion')->willReturn('400.24210101');
        $configData->expects(self::never())->method('setDatabaseVersion');
        $this->database->expects(self::never())->method('runQueryRaw');

        self::assertTrue($this->upgradeDatabase->apply('400.24210101', $configData));
    }

    #[Test]
    public function previousBuildIsOlderThanTotpSchemaBuild(): void
    {
        self::assertTrue(\SP\Domain\Common\Providers\Version::checkVersion(
            '400.24210101',
            UpgradeDatabase::TOTP_SCHEMA_VERSION
        ));
        self::assertFalse(\SP\Domain\Common\Providers\Version::checkVersion(
            UpgradeDatabase::TOTP_SCHEMA_VERSION,
            '400.24210101'
        ));
    }

    #[Test]
    public function testNormalizedVersionIsAtOrAboveDatabaseUpgrade(): void
    {
        $normalized = \SP\Domain\Common\Providers\Version::getVersionStringNormalized();

        self::assertFalse(
            \SP\Domain\Common\Providers\Version::checkVersion($normalized, '400.24210101'),
            sprintf('Version::getVersionStringNormalized() (%s) must not lag behind 400.24210101', $normalized)
        );
    }

    /**
     * @throws Exception
     * @throws UpgradeException
     */
    #[Test]
    public function testUpgradeWithException(): void
    {
        $configData = $this->createMock(ConfigDataInterface::class);

        $this->database->expects($this->once())
                       ->method('runQueryRaw')
                       ->willThrowException(new RuntimeException('test'));

        $configData->expects($this->never())
                   ->method('setDatabaseVersion');

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('Error while updating the database');

        $this->upgradeDatabase->apply('400.24210101', $configData);
    }

    /**
     * @throws Exception
     * @throws UpgradeException
     */
    #[Test]
    public function testUpgradeWithFileException(): void
    {
        $configData = $this->createMock(ConfigDataInterface::class);

        $this->database->expects($this->never())
                       ->method('runQueryRaw');

        $configData->expects($this->never())
                   ->method('setDatabaseVersion');

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessageMatches('/Failed to open stream: .*/');

        $this->upgradeDatabase->apply('400.00000000', $configData);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $this->upgradeDatabase = new UpgradeDatabase(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->database,
            $this->pathsContext[Path::SQL],
            new \SP\Infrastructure\Database\DatabaseFileFactory(),
            $this->createStub(TotpEnrollmentSchema::class)
        );
    }
}
