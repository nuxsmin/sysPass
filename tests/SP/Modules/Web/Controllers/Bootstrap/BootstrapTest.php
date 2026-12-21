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

namespace SP\Tests\Modules\Web\Controllers\Bootstrap;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Context\Session;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;

/**
 * Class BootstrapTest
 */
#[Group('integration')]
class BootstrapTest extends IntegrationTestCase
{
    #[Test]
    public function acquiredLockIsReleasedAfterSuccessfulDispatch(): void
    {
        $lock = $this->createMock(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class);
        $lock->expects(self::once())->method('acquire');
        $lock->expects(self::once())->method('release');
        $module = $this->createStub(\SP\Domain\Core\Bootstrap\ModuleInterface::class);
        $module->method('getName')->willReturn('web');
        $module->method('initialize')->willReturnCallback(static function () use ($lock): void {
            $lock->acquire();
        });
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'userPassReset/index']),
            [\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class => $lock,
                \SP\Domain\Core\Bootstrap\ModuleInterface::class => $module]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
    }
    #[Test]
    public function lockIsReleasedWhenInitializationFailsAfterAcquisition(): void
    {
        $lock = $this->createMock(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class);
        $lock->expects(self::once())->method('acquire');
        $lock->expects(self::once())->method('release');
        $module = $this->createStub(\SP\Domain\Core\Bootstrap\ModuleInterface::class);
        $module->method('getName')->willReturn('web');
        $module->method('initialize')->willReturnCallback(static function () use ($lock): void {
            $lock->acquire();
            throw new \RuntimeException('synthetic initialization failure');
        });
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'userPassReset/index']),
            [\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class => $lock,
                \SP\Domain\Core\Bootstrap\ModuleInterface::class => $module]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
    }
    #[Test]
    public function requestReleasesTheMasterPasswordLock(): void
    {
        $lock = $this->createMock(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class);
        $lock->expects(self::once())->method('release');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'userPassReset/index']),
            [\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class => $lock]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('embeddedEnvironmentOutputChecker')]
    public function embeddedEnvironment(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userPassReset/index'])
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            ob_end_clean();
        }
    }

    public function embeddedEnvironmentOutputChecker(string $output): void
    {
        $data = $this->environmentFromPage($output);

        $properties = [
            'lang',
            'locale',
            'app_root',
            'max_file_size',
            'check_updates',
            'check_notices',
            'check_notifications',
            'timezone',
            'debug',
            'cookies_enabled',
            'plugins',
            'loggedin',
            'authbasic_autologin',
            'pki_key',
            'pki_max_size',
            'import_allowed_mime',
            'files_allowed_mime',
            'session_timeout',
            'csrf',
        ];

        self::assertCount(count($properties), $data);

        foreach ($properties as $property) {
            self::assertArrayHasKey($property, $data);
        }
    }

    #[Test]
    public function embeddedEnvironmentAnonymousVsIncompleteVsAdminVsDemoAndFallbacks(): void
    {
        // 1. Anonymous visitor with PKI failure + PluginManager exception
        $anonCtx = $this->createStub(\SP\Domain\Core\Context\SessionContext::class);
        $anonCtx->method('isLoggedIn')->willReturn(false);
        $anonCtx->method('getAuthCompleted')->willReturn(false);
        $anonCtx->method('getUserData')->willReturn(new \SP\Domain\User\Dtos\UserDto());
        $anonCtx->method('getCSRF')->willReturn('anon-csrf-ignored');

        $failingPki = $this->createStub(\SP\Domain\Core\Crypt\CryptPKIHandler::class);
        $failingPki->method('getPublicKey')->willThrowException(new \SP\Domain\Core\Exceptions\FileException('pki-missing'));

        $failingPluginMgr = $this->createStub(\SP\Domain\Plugin\Ports\PluginManagerService::class);
        $failingPluginMgr->method('getEnabled')->willThrowException(new \RuntimeException('plugin-db-down'));

        $anonData = $this->dispatchEnvironment([
            \SP\Domain\Core\Context\Context::class => $anonCtx,
            \SP\Domain\Core\Crypt\CryptPKIHandler::class => $failingPki,
            \SP\Domain\Plugin\Ports\PluginManagerService::class => $failingPluginMgr,
        ]);
        self::assertFalse($anonData['loggedin']);
        self::assertFalse($anonData['check_updates']);
        self::assertFalse($anonData['check_notices']);
        self::assertFalse($anonData['check_notifications']);
        self::assertSame([], $anonData['plugins']);
        self::assertSame('', $anonData['pki_key']);
        self::assertNull($anonData['csrf']);
        self::assertFalse($anonData['debug']);

        // 2. Incomplete session (isLoggedIn=true, getAuthCompleted=false) exposes check_notifications and csrf, while suppressing update/notice flags
        $baseUser = $this->getUserDataDto();
        $incompleteUser = $baseUser->mutate([
            'isAdminApp' => true,
            'preferences' => $baseUser->preferences->mutate(['checkNotifications' => true]),
        ]);
        $incompleteCtx = $this->createStub(\SP\Domain\Core\Context\SessionContext::class);
        $incompleteCtx->method('isLoggedIn')->willReturn(true);
        $incompleteCtx->method('getAuthCompleted')->willReturn(false);
        $incompleteCtx->method('getUserData')->willReturn($incompleteUser);
        $incompleteCtx->method('getUserProfile')->willReturn($this->getUserProfile());
        $incompleteCtx->method('getCSRF')->willReturn('incomplete-csrf');

        $incompleteData = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => $incompleteCtx],
            ['isCheckUpdates' => true, 'isCheckNotices' => true]
        );
        self::assertTrue($incompleteData['loggedin']);
        self::assertFalse($incompleteData['check_updates']);
        self::assertFalse($incompleteData['check_notices']);
        self::assertTrue($incompleteData['check_notifications']);
        self::assertSame('incomplete-csrf', $incompleteData['csrf']);

        // 3. Completed normal non-admin user: updates/notices false unless demo mode enabled
        $normalUser = $this->getUserDataDto()->mutate(['isAdminApp' => false]);
        $normalCtx = $this->createStub(\SP\Domain\Core\Context\SessionContext::class);
        $normalCtx->method('isLoggedIn')->willReturn(true);
        $normalCtx->method('getAuthCompleted')->willReturn(true);
        $normalCtx->method('getUserData')->willReturn($normalUser);
        $normalCtx->method('getUserProfile')->willReturn($this->getUserProfile());
        $normalCtx->method('getCSRF')->willReturn('user-csrf');

        $normalData = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => $normalCtx],
            ['isCheckUpdates' => true, 'isCheckNotices' => true, 'isDemoEnabled' => false, 'isDebug' => false]
        );
        self::assertTrue($normalData['loggedin']);
        self::assertFalse($normalData['check_updates']);
        self::assertFalse($normalData['check_notices']);
        self::assertFalse($normalData['debug']);

        // 4. Non-admin in demo mode + debug mode enabled
        $demoData = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => $normalCtx],
            ['isCheckUpdates' => true, 'isCheckNotices' => true, 'isDemoEnabled' => true, 'isDebug' => true]
        );
        self::assertTrue($demoData['check_updates']);
        self::assertTrue($demoData['check_notices']);
        self::assertTrue($demoData['debug']);

        // 5. Completed admin user with checkUpdates/checkNotices
        $adminUser = $this->getUserDataDto()->mutate(['isAdminApp' => true]);
        $adminCtx = $this->createStub(\SP\Domain\Core\Context\SessionContext::class);
        $adminCtx->method('isLoggedIn')->willReturn(true);
        $adminCtx->method('getAuthCompleted')->willReturn(true);
        $adminCtx->method('getUserData')->willReturn($adminUser);
        $adminCtx->method('getUserProfile')->willReturn($this->getUserProfile());
        $adminCtx->method('getCSRF')->willReturn('admin-csrf');

        $adminData = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => $adminCtx],
            ['isCheckUpdates' => true, 'isCheckNotices' => true, 'isDemoEnabled' => false]
        );
        self::assertTrue($adminData['check_updates']);
        self::assertTrue($adminData['check_notices']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $configOverrides
     * @return array<string, mixed>
     */
    private function dispatchEnvironment(array $overrides, array $configOverrides = [], array $server = []): array
    {
        // This full page supports both anonymous and signed-in users without clearing login state.
        $configOverrides['isMailEnabled'] = true;
        $configData = self::createConfiguredStub(
            \SP\Domain\Config\Ports\ConfigDataInterface::class,
            array_merge($this->getConfigData(), $configOverrides)
        );
        $configService = $this->createStub(\SP\Domain\Config\Ports\ConfigFileService::class);
        $configService->method('getConfigData')->willReturn($configData);
        $overrides[\SP\Domain\Config\Ports\ConfigFileService::class] = $configService;
        $overrides[\SP\Domain\Config\Ports\ConfigDataInterface::class] = $configData;

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userPassReset/index'], [], [], $server),
            $overrides
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            ob_end_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, (int)$response->code());

        return $this->environmentFromPage((string)$response->body());
    }

    private function environmentFromPage(string $output): array
    {
        self::assertSame(1, preg_match_all('~<script type="application/json" id="sp-environment">(.*?)</script>~s', $output, $matches));

        return json_decode($matches[1][0], true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function fullPageHasAuthenticatedEnvironmentEvenWithAjaxFlag(): void
    {
        $context = $this->getContext();
        $context->method('getCSRF')->willReturn('synthetic-page-token');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'index/index', 'isAjax' => '1']),
            [\SP\Domain\Core\Context\Context::class => $context]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        $data = $this->environmentFromPage((string)$container->get(\Klein\Response::class)->body());
        self::assertTrue($data['loggedin']);
        self::assertSame('synthetic-page-token', $data['csrf']);
    }

    #[Test]
    public function environmentEscapesHostilePluginDataInScriptContext(): void
    {
        $hostile = '</script><img src=x onerror=alert(1)><!-- & "';
        $plugins = $this->createStub(\SP\Domain\Plugin\Ports\PluginManagerService::class);
        $plugin = new \SP\Domain\Plugin\Models\Plugin(['name' => $hostile]);
        $plugins->method('getEnabled')->willReturn([$plugin]);

        $data = $this->dispatchEnvironment([\SP\Domain\Plugin\Ports\PluginManagerService::class => $plugins]);
        self::assertSame([$plugin->jsonSerialize()], $data['plugins']);
    }

    #[Test]
    #[TestWith([[], false])]
    #[TestWith([['PHP_AUTH_USER' => 'alice'], false])]
    #[TestWith([['REMOTE_USER' => 'bob'], false])]
    #[TestWith([['REMOTE_USER' => 'alice'], true])]
    #[TestWith([['REMOTE_USER' => 'alice-alias'], true])]
    public function environmentRequiresTheTrustedBrowserIdentity(array $server, bool $allowed): void
    {
        $user = $this->getUserDataDto()->mutate(['login' => 'alice', 'ssoLogin' => 'alice-alias', 'isAdminApp' => true]);
        $context = $this->createMock(\SP\Domain\Core\Context\SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($user);
        $context->method('getUserProfile')->willReturn($this->getUserProfile());
        // Full page initialization also reads CSRF for the request checks.
        $context->method('getCSRF')->willReturn('synthetic-csrf');
        $context->expects($allowed ? self::never() : self::once())->method('setAuthCompleted')->with(false);

        $data = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => $context],
            ['isAuthBasicEnabled' => true, 'isCheckUpdates' => true, 'isCheckNotices' => true],
            $server,
        );

        self::assertSame($allowed, $data['loggedin']);
        self::assertSame($allowed, $data['check_updates']);
        self::assertSame($allowed, $data['check_notices']);
        self::assertSame($allowed ? 'synthetic-csrf' : null, $data['csrf']);
        if (!$allowed) {
            self::assertFalse($data['check_notifications']);
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    public function missingTrustedIdentityInvalidatesTheStoredSession(): void
    {
        $session = new Session();
        $session->initialize();
        $session->setUserData($this->getUserDataDto());
        $session->setAuthCompleted(true);
        $session->setTotpRecoveryEnabledAtLogin(true);
        $session->setCSRF('synthetic-csrf');
        $oldId = session_id();
        Session::close();

        $data = $this->dispatchEnvironment(
            [\SP\Domain\Core\Context\Context::class => new Session(), \SessionHandlerInterface::class => null],
            ['isAuthBasicEnabled' => true],
        );
        self::assertFalse($data['loggedin']);
        self::assertNull($data['csrf']);

        session_id($oldId);
        $reopened = new Session();
        $reopened->initialize();
        try {
            self::assertFalse($reopened->isLoggedIn());
            self::assertFalse($reopened->getAuthCompleted());
            self::assertNull($reopened->getCSRF());
        } finally {
            $reopened->invalidate();
        }
    }

    #[Test]
    public function exceptionEnvelopesRedactTracesAndMapClientVsInternalErrors(): void
    {
        $user = $this->getUserDataDto()->mutate(['login' => 'alice', 'isAdminApp' => true]);
        $context = $this->createStub(\SP\Domain\Core\Context\SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($user);
        $context->method('getUserProfile')->willReturn($this->getUserProfile());

        $cases = [
            'validation' => [
                'exception' => \SP\Domain\Core\Exceptions\ValidationException::error(
                    'Invalid input field',
                    'sensitive-hint-should-not-leak'
                ),
                'expectedCode' => 400,
                'expectedDescription' => 'Invalid input field',
                'expectExceptionEvent' => false,
                'forbiddenSubstrings' => ['sensitive-hint-should-not-leak', 'BootstrapTest', 'getByFilter'],
            ],
            'duplicated' => [
                'exception' => \SP\Domain\Core\Exceptions\DuplicatedItemException::error(
                    'Duplicate item',
                    'sensitive-dup-hint'
                ),
                'expectedCode' => 400,
                'expectedDescription' => 'Duplicate item',
                'expectExceptionEvent' => false,
                'forbiddenSubstrings' => ['sensitive-dup-hint', 'BootstrapTest', 'getByFilter'],
            ],
            'auth' => [
                'exception' => new \SP\Domain\Auth\Services\AuthException('Authentication rejected'),
                'expectedCode' => 400,
                'expectedDescription' => 'Authentication rejected',
                'expectExceptionEvent' => false,
                'forbiddenSubstrings' => ['BootstrapTest', 'getByFilter'],
            ],
            'query' => [
                'exception' => \SP\Domain\Core\Exceptions\QueryException::critical(
                    'SQLSTATE[42000]: secret_table_leak',
                    '42000'
                ),
                'expectedCode' => 500,
                'expectedDescription' => 'Internal error',
                'expectExceptionEvent' => true,
                'forbiddenSubstrings' => ['SQLSTATE', 'secret_table_leak', 'BootstrapTest'],
            ],
            'sp_exception' => [
                'exception' => \SP\Domain\Core\Exceptions\NoSuchItemException::info('Item missing'),
                'expectedCode' => 500,
                'expectedDescription' => 'Item missing',
                'expectExceptionEvent' => true,
                'forbiddenSubstrings' => ['BootstrapTest', 'getByFilter'],
            ],
            'runtime_exception' => [
                'exception' => new \RuntimeException('db-password-secret-value'),
                'expectedCode' => 500,
                'expectedDescription' => 'Internal error',
                'expectExceptionEvent' => true,
                'forbiddenSubstrings' => ['db-password-secret-value', 'BootstrapTest', 'getByFilter'],
            ],
            'php_type_error' => [
                'exception' => new \TypeError('internal-type-mismatch-secret'),
                'expectedCode' => 500,
                'expectedDescription' => 'Internal error',
                'expectExceptionEvent' => true,
                'forbiddenSubstrings' => ['internal-type-mismatch-secret', 'BootstrapTest', 'getByFilter'],
            ],
        ];

        foreach ($cases as $label => $case) {
            $lock = $this->createMock(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class);
            $lock->expects(self::once())->method('acquire');
            $lock->expects(self::once())->method('release');
            $searchService = $this->createStub(\SP\Domain\Account\Ports\AccountSearchService::class);
            $throwFromInnerCall = static function (string $syntheticSecret) use ($case): never {
                throw $case['exception'];
            };
            $searchService->method('getByFilter')->willReturnCallback(
                static fn() => $throwFromInnerCall('trace-arg-secret-marker')
            );

            $events = [];
            $dispatcher = new \SP\Core\Events\EventDispatcher();
            $dispatcher->attach(new class($events) implements \SP\Domain\Core\Events\EventReceiver {
                /** @param array<int, string> $events */
                public function __construct(private array &$events) {}

                public function update(string $eventType, \SP\Domain\Core\Events\Event $event): void
                {
                    $this->events[] = $eventType;
                }

                public function getEvents(): ?string
                {
                    return '*';
                }
            });

            $container = $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/search']),
                [
                    \SP\Domain\Core\Context\Context::class => $context,
                    \SP\Domain\Account\Ports\AccountSearchService::class => $searchService,
                    \SP\Core\Events\EventDispatcher::class => $dispatcher,
                    \SP\Domain\Core\Events\EventDispatcherInterface::class => $dispatcher,
                    \SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class => $lock,
                ]
            );

            ob_start();
            try {
                IntegrationTestCase::runApp($container);
            } finally {
                $body = (string) ob_get_clean();
            }

            /** @var \Klein\Response $response */
            $response = $container->get(\Klein\Response::class);
            self::assertSame($case['expectedCode'], (int) $response->code(), $label . ': ' . $body);

            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $decoded['status'] ?? null, $label);
            self::assertSame($case['expectedDescription'], $decoded['description'] ?? null, $label);
            self::assertArrayHasKey('data', $decoded, $label);
            self::assertNull($decoded['data'], $label);
            self::assertStringNotContainsString('trace-arg-secret-marker', $body, $label);

            foreach ($case['forbiddenSubstrings'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $body, $label);
            }

            if ($case['expectExceptionEvent']) {
                self::assertContains('exception', $events, $label);
            } else {
                self::assertNotContains('exception', $events, $label);
            }
        }
    }
}
