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

namespace SP\Tests\Core\Definitions;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Upgrade\Ports\UpgradeHandlerService;
use SP\Domain\Upgrade\Ports\UpgradeService;
use SP\Domain\Upgrade\Services\Upgrade;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Domain\Upgrade\Services\UpgradeDurablePayloads;
use SP\Tests\IntegrationTestCase;
use Throwable;

/**
 * Verifies that every Domain port has a working explicit container binding.
 *
 * Ports that cannot be resolved yet are listed explicitly with the reason.
 * The list is a ratchet: adding a port without a binding fails the test, and
 * fixing a listed port fails until its entry is removed.
 */
#[Group('integration')]
final class ContainerWiringTest extends IntegrationTestCase
{
    private const PORTS_PATH = '/lib/SP/Domain';

    /**
     * Known unresolved ports, grouped by reason.
     *
     * @var array<string, string>
     */
    private const EXPECTED_UNRESOLVED = [
        // Module-specific adapters need request/base-url data or a module binding.
        'SP\Domain\Api\Ports\ApiRequestService' => 'API module binding',
        'SP\Domain\Api\Ports\ApiService' => 'API module binding',
        'SP\Domain\Api\Ports\HelpProvider' => 'module-specific help implementations',
        'SP\Domain\CustomField\Ports\CustomFieldAdapter' => 'module-specific baseUrl',
        'SP\Domain\Html\Ports\MinifyService' => 'web module binding (MinifyJs/MinifyCss)',
        'SP\Domain\Plugin\Ports\Plugin' => 'plugin runtime',
        'SP\Domain\Plugin\Ports\PluginDataStorage' => 'plugin runtime',
        'SP\Domain\Plugin\Ports\PluginOperationInterface' => 'plugin runtime',
        'SP\Domain\Plugin\Ports\PluginUpgraderInterface' => 'plugin runtime',

        // Ports constructed with a runtime path or request data.
        'SP\Domain\Auth\Ports\LdapAuthService' => 'request-dependent',
        'SP\Domain\Auth\Ports\LdapService' => 'request-dependent',
        'SP\Domain\Auth\Ports\LoginAuthHandlerService' => 'request-dependent',
        'SP\Domain\Auth\Ports\LoginMasterPassService' => 'request-dependent',
        'SP\Domain\Auth\Ports\LoginService' => 'request-dependent',
        'SP\Domain\Auth\Ports\LoginUserService' => 'request-dependent',
        'SP\Domain\Crypt\Ports\SecureSessionService' => 'runtime cache path',
        'SP\Domain\File\Ports\ArchiveHandlerInterface' => 'runtime path',
        'SP\Domain\File\Ports\DirectoryHandlerService' => 'runtime path',
        'SP\Domain\File\Ports\FileHandlerInterface' => 'runtime path',
        'SP\Domain\Storage\Ports\XmlFileStorageService' => 'runtime path',
        'SP\Domain\Storage\Ports\YamlFileStorageService' => 'runtime path',

        // Marker, value object or multi-implementation ports, not single services.
        'SP\Domain\Account\Ports\AccountSearchConstants' => 'constants interface',
        'SP\Domain\Common\Ports\Dto' => 'value object interface',
        'SP\Domain\Common\Ports\UseCase' => 'use case marker interface',
        'SP\Domain\Database\Ports\QueryDataInterface' => 'value object interface',
        'SP\Domain\Export\Ports\XmlExportEntityService' => 'abstract/multiple implementations',
        'SP\Domain\Import\Ports\ItemsImportService' => 'multiple implementations',
        'SP\Domain\ItemPreset\Ports\ItemPresetInterface' => 'value object interface',
        'SP\Domain\ItemPreset\Ports\PresetInterface' => 'marker interface',
        'SP\Domain\Log\Ports\ProviderInterface' => 'marker interface',
        'SP\Domain\Upgrade\Ports\UpgradeHandlerService' => 'multiple implementations',
    ];

    #[Test]
    public function everyPortResolvesOrIsDocumented(): void
    {
        $container = $this->buildContainer(self::buildRequest('get', 'index.php'));
        $ports = $this->portInterfaces();

        self::assertNotEmpty($ports);

        $unexpectedErrors = [];
        $resolvedExpectedPorts = [];

        foreach ($ports as $port) {
            try {
                $container->get($port);

                if (isset(self::EXPECTED_UNRESOLVED[$port])) {
                    $resolvedExpectedPorts[] = $port;
                }
            } catch (Throwable $e) {
                if (!isset(self::EXPECTED_UNRESOLVED[$port])) {
                    $unexpectedErrors[$port] = $e->getMessage();
                }
            }
        }

        self::assertSame(
            [],
            $resolvedExpectedPorts,
            sprintf(
                "These ports now resolve. Remove them from EXPECTED_UNRESOLVED:\n%s",
                implode("\n", $resolvedExpectedPorts)
            )
        );

        self::assertSame(
            [],
            $unexpectedErrors,
            sprintf(
                "The container cannot resolve %d of %d Domain ports:\n%s",
                count($unexpectedErrors),
                count($ports),
                $this->formatErrors($unexpectedErrors)
            )
        );
    }

    #[Test]
    public function durablePayloadHandlerResolves(): void
    {
        $container = $this->buildContainer(self::buildRequest('get', 'index.php'));

        self::assertInstanceOf(
            UpgradeDurablePayloads::class,
            $container->get(UpgradeDurablePayloads::class)
        );
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['320.0', ['durable', '400.24210101', '400.26112701', '400.26112702', '400.26112801', '400.26112802', '400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.24210101', ['400.26112701', '400.26112702', '400.26112801', '400.26112802', '400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.26112701', ['400.26112702', '400.26112801', '400.26112802', '400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.26112702', ['400.26112801', '400.26112802', '400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.26112801', ['400.26112802', '400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.26112802', ['400.26120201', '400.26122101', '400.26122201']])]
    #[TestWith(['400.26120201', ['400.26122101', '400.26122201']])]
    #[TestWith(['400.26122101', ['400.26122201']])]
    #[TestWith(['400.26122201', []])]
    public function upgradeServiceRegistersAndSelectsDurableAndDatabaseHandlers(string $version, array $expected): void
    {
        $order = [];

        $durable = $this->createMock(UpgradeHandlerService::class);
        $durable->expects(self::exactly(in_array('durable', $expected, true) ? 1 : 0))
                ->method('apply')
                ->with('4.0.0', self::isInstanceOf(ConfigDataInterface::class))
                ->willReturnCallback(static function () use (&$order): bool {
                    $order[] = 'durable';

                    return true;
                });

        $database = $this->createMock(UpgradeHandlerService::class);
        $database->expects(self::exactly(count(array_diff($expected, ['durable']))))
                 ->method('apply')
                 ->willReturnCallback(static function (string $version) use (&$order): bool {
                     $order[] = $version;

                     return true;
                 });

        $configData = $this->createStub(ConfigDataInterface::class);

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php'),
            [
                UpgradeDurablePayloads::class => $durable,
                UpgradeDatabase::class => $database,
            ]
        );

        $upgradeService = $container->get(UpgradeService::class);

        self::assertInstanceOf(Upgrade::class, $upgradeService);

        $upgradeService->upgrade($version, $configData);

        self::assertSame($expected, $order);
    }

    /**
     * @return list<string>
     */
    private function portInterfaces(): array
    {
        $root = dirname(__DIR__, 4);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root . self::PORTS_PATH,
                RecursiveDirectoryIterator::SKIP_DOTS
            )
        );

        $ports = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php'
                || !str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'Ports' . DIRECTORY_SEPARATOR)
            ) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $relative = preg_replace('#^lib/#', '', $relative);
            $interface = str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

            if (interface_exists($interface)) {
                $ports[] = $interface;
            }
        }

        sort($ports);

        return $ports;
    }

    /**
     * @param array<string, string> $errors
     */
    private function formatErrors(array $errors): string
    {
        $lines = [];

        foreach ($errors as $port => $message) {
            $lines[] = sprintf('%s: %s', $port, $message);
        }

        return implode("\n", $lines);
    }
}
