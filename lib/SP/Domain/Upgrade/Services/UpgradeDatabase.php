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

namespace SP\Domain\Upgrade\Services;

use Exception;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Log\LoggerInterface;
use SP\Domain\Core\Log\NullLogger;
use SP\Domain\Common\Attributes\UpgradeVersion;
use SP\Domain\Common\Services\Service;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Upgrade\Ports\UpgradeHandlerService;
use SP\Domain\Database\Ports\DatabaseFileFactoryInterface;
use SP\Domain\Totp\Ports\TotpEnrollmentSchema;

use function SP\__u;

/**
 * Class UpgradeDatabase
 */
#[UpgradeVersion('400.24210101')]
#[UpgradeVersion(UpgradeDatabase::TOTP_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::TOTP_RECOVERY_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::TOTP_WEB_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::TOTP_WEB_SESSION_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::TOTP_POLICY_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::NOTIFICATION_READ_SCHEMA_VERSION)]
#[UpgradeVersion(UpgradeDatabase::NOTIFICATION_REMOVAL_SCHEMA_VERSION)]
final class UpgradeDatabase extends Service implements UpgradeHandlerService
{
    public const TOTP_SCHEMA_VERSION = '400.26112701';
    public const TOTP_RECOVERY_SCHEMA_VERSION = '400.26112702';
    public const TOTP_WEB_SCHEMA_VERSION = '400.26112801';
    public const TOTP_WEB_SESSION_SCHEMA_VERSION = '400.26112802';
    public const TOTP_POLICY_SCHEMA_VERSION = '400.26120201';
    public const NOTIFICATION_READ_SCHEMA_VERSION = '400.26122101';
    public const NOTIFICATION_REMOVAL_SCHEMA_VERSION = '400.26122201';

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly DatabaseInterface $database,
        private readonly string $sqlPath,
        private readonly DatabaseFileFactoryInterface $databaseFileFactory,
        private readonly TotpEnrollmentSchema $totpEnrollmentSchema,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * @throws UpgradeException
     */
    public function apply(string $version, ConfigDataInterface $configData): bool
    {
        $completed = $configData->getDatabaseVersion();
        if (Version::normalizeVersionForCompare($completed) === Version::normalizeVersionForCompare($version)
            || Version::checkVersion($version, $completed)) {
            // An interrupted upgrade can leave database progress ahead of the app/config versions.
            $this->validateTotpSchema($version);

            return true;
        }

        $count = 0;

        foreach ($this->getQueriesFromFile($version) as $query) {
            $count++;

            $this->eventDispatcher->notify(
                'upgrade.db.process',
                new Event($this, EventMessage::build()->addDetail(__u('Version'), $version))
            );

            try {
                $this->database->runQueryRaw($query);
            } catch (Exception $e) {
                $this->logger->debug('SQL: ' . $query);

                $this->eventDispatcher->notify(
                    'exception',
                    new Event(
                        $this,
                        EventMessage::build()
                            ->addDescription(__u('Error while updating the database'))
                            ->addDetail('ERROR', sprintf('%s (%s)', $e->getMessage(), $e->getCode()))
                    )
                );

                throw UpgradeException::error(__u('Error while updating the database'));
            }
        }

        if ($count === 0) {
            $this->logger->error(__u('Update file does not contain data'));

            throw UpgradeException::error(__u('Update file does not contain data'), $version);
        }

        $this->validateTotpSchema($version);

        $configData->setDatabaseVersion($version);

        $this->eventDispatcher->notify(
            'upgrade.db.process',
            new Event(
                $this,
                EventMessage::build()->addDescription(__u('Database updating was completed successfully.'))
            )
        );

        return true;
    }

    private function validateTotpSchema(string $version): void
    {
        if ($version === self::TOTP_SCHEMA_VERSION) {
            $this->totpEnrollmentSchema->assertValid();
        } elseif ($version === self::TOTP_RECOVERY_SCHEMA_VERSION) {
            $this->totpEnrollmentSchema->assertRecoveryValid();
        } elseif ($version === self::TOTP_WEB_SCHEMA_VERSION) {
            $this->totpEnrollmentSchema->assertWebStateValid();
        } elseif ($version === self::TOTP_WEB_SESSION_SCHEMA_VERSION) {
            $this->totpEnrollmentSchema->assertWebSessionGenerationValid();
        } elseif ($version === self::TOTP_POLICY_SCHEMA_VERSION) {
            $this->totpEnrollmentSchema->assertPolicyValid();
        }
    }

    /**
     * @throws UpgradeException
     */
    private function getQueriesFromFile(string $version): iterable
    {
        $filename = implode(DIRECTORY_SEPARATOR, [$this->sqlPath, str_replace('.', '', $version) . '.sql']);

        try {
            return $this->databaseFileFactory->create($filename)->parse('$$');
        } catch (Exception $e) {
            throw UpgradeException::error($e->getMessage());
        }
    }
}
