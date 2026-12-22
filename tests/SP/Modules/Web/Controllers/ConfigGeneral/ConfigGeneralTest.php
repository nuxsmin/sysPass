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

namespace SP\Tests\Modules\Web\Controllers\ConfigGeneral;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\IntegrationTestCase;

/**
 * Class ConfigGeneralTest
 */
#[Group('integration')]
class ConfigGeneralTest extends IntegrationTestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function save()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $this->getConfigParams()
            )
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":null}');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[TestWith(['dark', 'dark', 'dark'])]
    #[TestWith(['default', null, 'light'])]
    #[TestWith(['auto', 'auto', 'light', 'light'])]
    public function savesGlobalAppearanceAndReturnsEffectiveMode(
        string $submittedMode,
        ?string $storedMode,
        string $effectiveMode,
        ?string $userMode = null
    ): void {
        $configData = $this->createMock(ConfigDataInterface::class);
        foreach ($this->getConfigData() as $getter => $value) {
            $configData->method($getter)->willReturn($value);
        }
        $configData->expects(self::once())->method('setSiteThemeMode')->with($storedMode)->willReturnSelf();
        $configService = $this->createMock(ConfigFileService::class);
        $configService->method('getConfigData')->willReturn($configData);
        $configService->expects(self::once())->method('save')->with($configData)->willReturnSelf();
        $request = IntegrationTestCase::buildRequest(
            'post',
            'index.php',
            ['r' => 'configGeneral/save'],
            array_replace($this->getConfigParams(), ['site_theme_mode' => $submittedMode])
        );
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate([
                'preferences' => new UserPreferences(['themeMode' => $userMode]),
            ]),
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $container = $this->buildContainer($request, [
            ConfigFileService::class => $configService,
            Context::class => $context,
        ]);

        $this->expectOutputString(
            '{"status":"OK","description":"Configuration updated","data":{"themeMode":"' . $effectiveMode . '"}}'
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[TestWith(['sepia'])]
    #[TestWith([['dark']])]
    public function rejectsInvalidGlobalAppearanceWithoutSaving(string|array $mode): void
    {
        $configService = $this->createMock(ConfigFileService::class);
        $configService->method('getConfigData')->willReturn(
            self::createConfiguredStub(ConfigDataInterface::class, $this->getConfigData())
        );
        $configService->expects(self::never())->method('save');
        $request = IntegrationTestCase::buildRequest(
            'post',
            'index.php',
            ['r' => 'configGeneral/save'],
            array_replace($this->getConfigParams(), ['site_theme_mode' => $mode])
        );
        $container = $this->buildContainer($request, [ConfigFileService::class => $configService]);

        $this->expectOutputRegex('/"status":"ERROR".*"description":"Invalid appearance mode"/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function saveAuthTokenLifetimesAsAdminStoresSeconds(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                array_merge($this->getConfigParams(), [
                    'auth_token_default_time' => '60',
                    'auth_token_max_time' => '180',
                ])
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
            ]
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":null}');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function nonAdminCannotModifyAuthTokenMaxTime(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                array_merge($this->getConfigParams(), [
                    'auth_token_max_time' => '180',
                ])
            )
        );

        $this->expectOutputRegex('/You don\'t have permission to do this operation/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function saveRejectsDefaultTokenLifetimeGreaterThanMax(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                array_merge($this->getConfigParams(), [
                    'auth_token_default_time' => '200',
                    'auth_token_max_time' => '100',
                ])
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
            ]
        );

        $this->expectOutputRegex('/Default token lifetime cannot exceed the maximum lifetime/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function saveRejectsNonPositiveTokenLifetime(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                array_merge($this->getConfigParams(), [
                    'auth_token_default_time' => '0',
                ])
            )
        );

        $this->expectOutputRegex('/Invalid default token lifetime/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function adminOverHttpsCanEnableMandatoryTotpPolicyAndRedirectsToLogin(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->with(self::callback(static fn(\SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand $cmd): bool =>
                $cmd->actorId > 0
                && $cmd->mandatory === true
                && $cmd->ipAddress === '127.0.0.1'
            ))
            ->willReturn(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-after-enable'), true));

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":{"url":"index.php?r=login\/index"}}');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function enablingMandatoryTotpPolicyIsRejectedWhileMaintenanceModeIsActive(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::never())->method('updatePolicy');

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = true;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputRegex('/Disable maintenance mode before enabling mandatory two-factor authentication/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function enablingMandatoryTotpPolicyWhileClearingMaintenanceUnlocksAppLockAndRedirects(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->willReturn(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-after-clear'), true));

        $appLock = $this->createMock(\SP\Domain\Core\Ports\AppLockHandler::class);
        $appLock->method('getLock')->willReturn(1);
        $appLock->expects(self::once())->method('unlock');

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
                \SP\Domain\Core\Ports\AppLockHandler::class => $appLock,
            ]
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":{"url":"index.php?r=login\/index"}}');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function unenrolledAdminCannotEnableMandatoryTotpPolicy(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->willThrowException(\SP\Domain\Totp\Exceptions\TotpPolicyException::actorNotEnrolled());

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputRegex('/Activate or set up your own authenticator before changing the mandatory two-factor authentication policy/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function nonAdminCannotChangeMandatoryTotpPolicyButCanSaveUnrelatedConfig(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-1'));
        $policy->expects(self::never())->method('updatePolicy');

        // Attempting to toggle mandatory policy via tampered POST is denied
        $tamperedParams = $this->getConfigParams();
        $tamperedParams['totp_policy_present'] = '1';
        $containerDenied = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $tamperedParams,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        ob_start();
        IntegrationTestCase::runApp($containerDenied);
        $deniedOutput = (string)ob_get_clean();
        self::assertMatchesRegularExpression('/You don\'t have permission to do this operation/', $deniedOutput);

        // Saving unrelated config without policy fields succeeds even when mandatory policy is active
        $containerAllowed = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $this->getConfigParams(),
            ),
            [
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":null}');

        IntegrationTestCase::runApp($containerAllowed);
    }

    #[Test]
    public function adminOverHttpsCanDisableMandatoryTotpPolicyWithoutLogoutRedirect(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-1'));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->with(self::callback(static fn(\SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand $cmd): bool =>
                $cmd->mandatory === false
            ))
            ->willReturn(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, 'gen-1'), true));

        $params = $this->getConfigParams();
        $params['totp_policy_present'] = '1';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputString('{"status":"OK","description":"Configuration updated","data":null}');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function adminOverHttpCannotChangeMandatoryTotpPolicy(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::never())->method('updatePolicy');

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputRegex('/HTTPS is required to change the mandatory authenticator policy/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function enablingMandatoryTotpPolicyWhenMaintenanceExitFailsInvalidatesActingSessionAndReturnsRecoveryError(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->willReturn(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-after-commit'), true));

        $appLock = $this->createMock(\SP\Domain\Core\Ports\AppLockHandler::class);
        $appLock->method('getLock')->willReturn(1);
        $appLock->expects(self::once())
            ->method('unlock')
            ->willThrowException(new \RuntimeException('disk read-only'));

        $session = $this->buildAdminSessionMock();

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $session,
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
                \SP\Domain\Core\Ports\AppLockHandler::class => $appLock,
            ]
        );

        ob_start();
        IntegrationTestCase::runApp($container);
        $output = (string)ob_get_clean();

        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $decoded['status']);
        self::assertStringContainsString('Clear maintenance mode on the server', $decoded['description']);
        self::assertTrue($decoded['data']['policyCommitted']);
        self::assertTrue($decoded['data']['maintenanceExitFailed']);
    }

    #[Test]
    public function enablingMandatoryTotpPolicyWhenConfigSaveFailsInvalidatesActingSessionAndReturnsRecoveryError(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(false);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->willReturn(new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-after-commit'), true));

        $configData = self::createConfiguredStub(
            \SP\Domain\Config\Ports\ConfigDataInterface::class,
            $this->getConfigData()
        );
        $configService = $this->createMock(\SP\Domain\Config\Ports\ConfigFileService::class);
        $configService->method('getConfigData')->willReturn($configData);
        $configService->expects(self::once())
            ->method('save')
            ->willThrowException(new \RuntimeException('config.xml write failed'));

        $session = $this->buildAdminSessionMock();

        $params = $this->getConfigParams();
        $params['maintenance_enabled'] = false;
        $params['totp_policy_present'] = '1';
        $params['totp_mandatory_enabled'] = 'on';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $session,
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
                \SP\Domain\Config\Ports\ConfigFileService::class => $configService,
            ]
        );

        ob_start();
        IntegrationTestCase::runApp($container);
        $output = (string)ob_get_clean();

        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $decoded['status']);
        self::assertTrue($decoded['data']['policyCommitted']);
        self::assertTrue($decoded['data']['maintenanceExitFailed']);
    }

    #[Test]
    public function inactiveOrUnenrolledAdminCannotDisableMandatoryTotpPolicy(): void
    {
        $policy = $this->createMock(\SP\Domain\Totp\Ports\TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('current')->willReturn(new \SP\Domain\Totp\Dtos\TotpPolicyState(true, 'gen-1'));
        $policy->expects(self::once())
            ->method('updatePolicy')
            ->with(self::callback(static fn(\SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand $cmd): bool =>
                $cmd->mandatory === false && $cmd->actorIsAdminApp === true
            ))
            ->willThrowException(\SP\Domain\Totp\Exceptions\TotpPolicyException::actorNotEnrolled());

        $params = $this->getConfigParams();
        $params['totp_policy_present'] = '1';

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configGeneral/save'],
                $params,
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                \SP\Domain\Core\Context\Context::class => $this->buildAdminContext(),
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );

        $this->expectOutputRegex('/Activate or set up your own authenticator before changing the mandatory two-factor authentication policy/');

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function endToEndServerRecoveryClearsMaintenanceLockAndCacheAfterPolicyCommitAndFailedMaintenanceExit(): void
    {
        $tmpDir = sys_get_temp_dir() . '/sp-totp-maint-recovery-' . bin2hex(random_bytes(8));
        mkdir($tmpDir, 0700, true);
        $configXml = $tmpDir . '/config.xml';
        $cacheFile = $tmpDir . '/config.cache';
        $lockFile = $tmpDir . '/.lock';

        try {
            $seedContext = $this->buildAdminContext();
            $version = \SP\Domain\Common\Providers\Version::getVersionStringNormalized();
            $initialData = (new \SP\Domain\Config\Adapters\ConfigData())
                ->setInstalled(true)
                ->setMaintenance(true)
                ->setAuthBasicEnabled(false)
                ->setSiteLang('en_US')
                ->setSiteTheme('material-blue')
                ->setDbName('syspass')
                ->setAppVersion($version)
                ->setConfigVersion($version)
                ->setDatabaseVersion($version)
                ->setPasswordSalt($this->passwordSalt);
            $seedConfig = new \SP\Domain\Config\Services\ConfigFile(
                new \SP\Infrastructure\File\XmlFileStorage(new \SP\Infrastructure\File\FileHandler($configXml, 'w+')),
                new \SP\Infrastructure\File\FileCache($cacheFile),
                $seedContext,
                $initialData,
            );
            $seedConfig->save($initialData);
            self::assertFileExists($configXml);
            self::assertFileExists($cacheFile);
            self::assertStringContainsString('<maintenance>1</maintenance>', (string)file_get_contents($configXml));

            $adminSession = $this->buildAdminSessionMock();
            $adminId = (int)$adminSession->getUserData()->id;
            $realLock = new \SP\Core\AppLock($lockFile, new \SP\Infrastructure\File\FileHandlerFactory());
            $realLock->lock($adminId, 'config');
            self::assertFileExists($lockFile);
            self::assertSame($adminId, $realLock->getLock());

            // Step 1: Mandatory policy commits, then config.xml save fails while attempting to exit maintenance mode.
            $committedPolicy = new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null);
            $policyRepo = new class($committedPolicy) implements \SP\Domain\Totp\Ports\TotpPolicyRepository {
                public function __construct(public \SP\Domain\Totp\Dtos\TotpPolicyState $state)
                {
                }

                public function current(): \SP\Domain\Totp\Dtos\TotpPolicyState
                {
                    return $this->state;
                }

                public function isMandatory(): bool
                {
                    return $this->state->mandatory;
                }

                public function policySessionGeneration(): ?string
                {
                    return $this->state->sessionGeneration;
                }

                public function updatePolicy(\SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand $command): \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult
                {
                    $changed = $this->state->mandatory !== $command->mandatory;
                    $this->state = new \SP\Domain\Totp\Dtos\TotpPolicyState(
                        $command->mandatory,
                        $command->mandatory ? 'gen-after-commit' : $this->state->sessionGeneration,
                    );

                    return new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult($this->state, $changed);
                }
            };

            $failingConfig = new class($configXml, $cacheFile, $seedContext) extends \SP\Domain\Config\Services\ConfigFile {
                public function __construct(string $xml, string $cache, \SP\Domain\Core\Context\Context $ctx)
                {
                    parent::__construct(
                        new \SP\Infrastructure\File\XmlFileStorage(new \SP\Infrastructure\File\FileHandler($xml, 'r+')),
                        new \SP\Infrastructure\File\FileCache($cache),
                        $ctx,
                    );
                }

                public function save(\SP\Domain\Config\Ports\ConfigDataInterface $configData, ?bool $commit = true): \SP\Domain\Config\Ports\ConfigFileService
                {
                    throw new \RuntimeException('simulated read-only config.xml failure');
                }
            };

            $params = $this->getConfigParams();
            $params['isAjax'] = 1;
            $params['maintenance_enabled'] = false;
            $params['totp_policy_present'] = '1';
            $params['totp_mandatory_enabled'] = 'on';

            $saveContainer = $this->buildContainer(
                IntegrationTestCase::buildRequest(
                    'post',
                    'index.php',
                    ['r' => 'configGeneral/save'],
                    $params,
                    [],
                    [
                        'HTTPS' => 'on',
                        'REMOTE_ADDR' => '127.0.0.1',
                        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                    ],
                ),
                [
                    \SP\Domain\Core\Context\Context::class => $adminSession,
                    \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policyRepo,
                    \SP\Domain\Config\Ports\ConfigFileService::class => $failingConfig,
                    \SP\Domain\Core\Ports\AppLockHandler::class => $realLock,
                ]
            );

            ob_start();
            try {
                IntegrationTestCase::runApp($saveContainer);
            } finally {
                $saveOutput = (string)ob_get_clean();
            }
            self::assertJson($saveOutput, 'Unexpected save output: ' . var_export($saveOutput, true));
            $decoded = json_decode($saveOutput, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $decoded['status'], $saveOutput);
            self::assertIsArray($decoded['data'], $saveOutput);
            self::assertTrue($decoded['data']['policyCommitted'], $saveOutput);
            self::assertTrue($decoded['data']['maintenanceExitFailed'], $saveOutput);
            self::assertTrue($policyRepo->isMandatory());
            self::assertStringContainsString('<maintenance>1</maintenance>', (string)file_get_contents($configXml));
            self::assertSame($adminId, $realLock->getLock());

            // Step 2: Subsequent unauthenticated request hits maintenance mode through real Init + ConfigFile + AppLock.
            $anonContext = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
            $anonContext->method('isLoggedIn')->willReturn(false);
            $anonContext->method('getUserData')->willReturn(new \SP\Domain\User\Dtos\UserDto());
            $trappedConfig = new \SP\Domain\Config\Services\ConfigFile(
                new \SP\Infrastructure\File\XmlFileStorage(new \SP\Infrastructure\File\FileHandler($configXml, 'r+')),
                new \SP\Infrastructure\File\FileCache($cacheFile),
                $anonContext,
            );
            $trappedLock = new \SP\Core\AppLock($lockFile, new \SP\Infrastructure\File\FileHandlerFactory());
            self::assertTrue($trappedConfig->getConfigData()->isMaintenance());
            self::assertSame($adminId, $trappedLock->getLock());

            $trappedContainer = $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'login/index']),
                [
                    \SP\Domain\Core\Context\Context::class => $anonContext,
                    \SP\Domain\Config\Ports\ConfigFileService::class => $trappedConfig,
                    \SP\Domain\Core\Ports\AppLockHandler::class => $trappedLock,
                    \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policyRepo,
                ]
            );
            $lockedRedirect = false;
            ob_start();
            try {
                IntegrationTestCase::runApp($trappedContainer);
            } catch (\Klein\Exceptions\LockedResponseException) {
                $lockedRedirect = true;
            } finally {
                $trappedOutput = (string)ob_get_clean();
            }
            self::assertTrue($lockedRedirect, 'Expected maintenance redirect to lock response; output: ' . $trappedOutput);
            $trappedResponse = $trappedContainer->get(\Klein\Response::class);
            self::assertSame(302, $trappedResponse->code());
            self::assertStringContainsString(
                rawurlencode(\SP\Modules\Web\Init::ROUTE_ERROR_MAINTENANCE),
                (string)$trappedResponse->headers()->get('Location')
            );
            self::assertStringNotContainsString('frmLogin', $trappedOutput);

            // Step 3: Apply the documented server recovery steps: set <maintenance>0</maintenance>, remove .lock and config.cache.
            $updatedXml = str_replace('<maintenance>1</maintenance>', '<maintenance>0</maintenance>', (string)file_get_contents($configXml));
            file_put_contents($configXml, $updatedXml);
            unlink($lockFile);
            unlink($cacheFile);

            // Step 4: Fresh request loads non-maintenance config, confirms no lock, and reaches login/index cleanly.
            $recoveredAnon = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
            $recoveredAnon->method('isLoggedIn')->willReturn(false);
            $recoveredAnon->method('getUserData')->willReturn(new \SP\Domain\User\Dtos\UserDto());
            $recoveredConfig = new \SP\Domain\Config\Services\ConfigFile(
                new \SP\Infrastructure\File\XmlFileStorage(new \SP\Infrastructure\File\FileHandler($configXml, 'r+')),
                new \SP\Infrastructure\File\FileCache($cacheFile),
                $recoveredAnon,
            );
            $recoveredLock = new \SP\Core\AppLock($lockFile, new \SP\Infrastructure\File\FileHandlerFactory());
            self::assertFalse($recoveredConfig->getConfigData()->isMaintenance());
            self::assertFalse($recoveredLock->getLock());
            self::assertFileExists($cacheFile);

            $recoveredContainer = $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'login/index']),
                [
                    \SP\Domain\Core\Context\Context::class => $recoveredAnon,
                    \SP\Domain\Config\Ports\ConfigFileService::class => $recoveredConfig,
                    \SP\Domain\Core\Ports\AppLockHandler::class => $recoveredLock,
                    \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policyRepo,
                ]
            );
            ob_start();
            try {
                IntegrationTestCase::runApp($recoveredContainer);
            } finally {
                $loginHtml = (string)ob_get_clean();
            }
            $recoveredResponse = $recoveredContainer->get(\Klein\Response::class);
            self::assertSame(200, $recoveredResponse->code());
            self::assertStringNotContainsString(
                rawurlencode(\SP\Modules\Web\Init::ROUTE_ERROR_MAINTENANCE),
                (string)$recoveredResponse->headers()->get('Location')
            );
            self::assertStringContainsString('frmLogin', $loginHtml);
            self::assertTrue($policyRepo->isMandatory());
        } finally {
            foreach ([$configXml, $cacheFile, $lockFile] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($tmpDir);
        }
    }

    private function buildAdminSessionMock(): \SP\Core\Context\Session&\PHPUnit\Framework\MockObject\MockObject
    {
        $session = $this->createMock(\SP\Core\Context\Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('wasEstablishedWithTotpRecovery')->willReturn(true);
        $session->method('getPendingLogin')->willReturn(null);
        $session->method('getLastActivity')->willReturn(time());
        $session->method('getSessionTimeout')->willReturn(600);
        $session->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['isAdminApp' => true]));
        $session->method('getUserProfile')->willReturn(new \SP\Domain\User\Models\ProfileData());
        $session->method('getTotpSessionGeneration')->willReturn(null);
        $session->method('getTotpPolicySessionGeneration')->willReturn(null);
        $session->expects(self::once())->method('invalidate');

        return $session;
    }

    private function buildAdminContext(): \SP\Domain\Core\Context\SessionContext
    {
        $context = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['isAdminApp' => true]));
        $context->method('getUserProfile')->willReturn(new \SP\Domain\User\Models\ProfileData());

        return $context;
    }

    private function getConfigParams(): array
    {
        return [
            'site_lang' => self::$faker->languageCode(),
            'site_theme' => self::$faker->colorName(),
            'session_timeout' => self::$faker->randomNumber(3),
            'app_url' => self::$faker->url(),
            'https_enabled' => self::$faker->boolean(),
            'debug_enabled' => self::$faker->boolean(),
            'maintenance_enabled' => self::$faker->boolean(),
            'check_updates_enabled' => self::$faker->boolean(),
            'check_notices_enabled' => self::$faker->boolean(),
            'encrypt_session_enabled' => self::$faker->boolean(),
            'log_enabled' => true,
            'syslog_enabled' => true,
            'syslog_remote_enabled' => true,
            'syslog_remote_server' => self::$faker->domainName(),
            'syslog_remote_port' => self::$faker->numberBetween(1, 999),
            'log_events' => ['test.eventA', 'test.eventB'],
            'proxy_enabled' => true,
            'proxy_server' => self::$faker->domainName(),
            'proxy_port' => self::$faker->numberBetween(1, 999),
            'proxy_user' => self::$faker->userName(),
            'proxy_pass' => self::$faker->password(),
            'authbasic_enabled' => true,
            'authbasic_autologin_enabled' => true,
            'authbasic_domain' => self::$faker->domainName(),
            'sso_default_group' => self::$faker->randomNumber(3),
            'sso_default_profile' => self::$faker->randomNumber(3),
        ];
    }
}
