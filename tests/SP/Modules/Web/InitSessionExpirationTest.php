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

namespace SP\Tests\Modules\Web;

use Defuse\Crypto\Key;
use Klein\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SessionHandlerInterface;
use SP\Core\Context\Session;
use SP\Core\Crypt\CryptSessionHandler;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\User\Dtos\UserDto;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\IntegrationTestCase;

/**
 * Integration tests verifying Init::initUserSession() invalidates expired
 * in-memory session state on the current request, including on NO_SESSION_ACTIVITY
 * endpoints without extending idle lifetimes.
 */
#[Group('integration')]
#[RunTestsInSeparateProcesses]
final class InitSessionExpirationTest extends IntegrationTestCase
{
    private const SESSION_TIMEOUT = 300;
    private const USER_AGENT      = 'InitSessionExpirationTest/1.0';
    private const REMOTE_ADDR     = '127.0.0.1';

    #[Test]
    public function staleTemporaryKeyIsClearedOnOtherAuthenticatedRequests(): void
    {
        $csrfToken = $this->seedPersistedSession(time());
        $seed = new Session();
        $seed->initialize();
        $seed->setTemporaryMasterPass('synthetic stale key');
        Session::close();
        $session = new Session();
        $keys = $this->createMock(TemporaryMasterPassService::class);
        $keys->expects(self::never())->method('isCurrentKey');
        $notifications = self::createStub(NotificationService::class);
        $notifications->method('getAllActiveForCurrentUser')->willReturn([]);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'items/notifications'], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => $csrfToken,
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
            ]),
            [Context::class => $session, TemporaryMasterPassService::class => $keys, NotificationService::class => $notifications]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        Session::close();
        $reopened = new Session();
        $reopened->initialize();
        self::assertSame('', $reopened->getTemporaryMasterPass());
        self::assertTrue($reopened->isLoggedIn());
    }

    #[Test]
    public function currentLegacyTemporaryKeyIsClearedOnOtherAuthenticatedRequests(): void
    {
        $csrfToken = $this->seedPersistedSession(time());
        $seed = new Session();
        $seed->initialize();
        $seed->setTemporaryMasterPass('synthetic current key');
        Session::close();
        $session = new Session();
        $keys = $this->createMock(TemporaryMasterPassService::class);
        $keys->expects(self::never())->method('isCurrentKey');
        $notifications = self::createStub(NotificationService::class);
        $notifications->method('getAllActiveForCurrentUser')->willReturn([]);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'items/notifications'], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => $csrfToken,
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
            ]),
            [Context::class => $session, TemporaryMasterPassService::class => $keys, NotificationService::class => $notifications]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        Session::close();
        $reopened = new Session();
        $reopened->initialize();
        self::assertSame('', $reopened->getTemporaryMasterPass());
        self::assertTrue($reopened->isLoggedIn());
    }

    #[Test]
    public function configurationViewPersistsStaleTemporaryKeyClearing(): void
    {
        $_SERVER['SERVER_SOFTWARE'] = 'synthetic';
        $this->seedPersistedSession(time());
        $seed = new Session();
        $seed->initialize();
        $seed->setTemporaryMasterPass('synthetic stale key');
        Session::close();

        $session = new Session();
        $keys = $this->createStub(TemporaryMasterPassService::class);
        $keys->method('isCurrentKey')->willReturn(false);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'], [], [], [
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
                'SERVER_SOFTWARE' => 'synthetic',
            ]),
            [Context::class => $session, TemporaryMasterPassService::class => $keys]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        Session::close();
        $reopened = new Session();
        $reopened->initialize();
        self::assertSame('', $reopened->getTemporaryMasterPass());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), [
            'getSessionTimeout' => self::SESSION_TIMEOUT,
        ]);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        parent::tearDown();
    }

    #[Test]
    public function expiredSessionInvalidatesInMemoryContextOnCurrentRequest(): void
    {
        $this->seedPersistedSession(time() - self::SESSION_TIMEOUT - 10);
        $session = new Session();

        $container = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/index'],
                [],
                [],
                [
                    'HTTP_USER_AGENT' => self::USER_AGENT,
                    'REMOTE_ADDR' => self::REMOTE_ADDR,
                ]
            ),
            [Context::class => $session]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertFalse($session->isLoggedIn());
        self::assertFalse($session->getAuthCompleted());
        self::assertNull($session->getCSRF());

        /** @var Response $response */
        $response = $container->get(Response::class);
        $headers = $response->headers()->all();
        $location = (string)($headers['location'] ?? $headers['Location'] ?? '');

        self::assertSame(302, $response->code());
        self::assertStringContainsString('r=login', $location);
    }

    #[Test]
    public function expiredSessionIsInvalidatedOnNoSessionActivityEndpoint(): void
    {
        $csrfToken = $this->seedPersistedSession(time() - self::SESSION_TIMEOUT - 10);
        $session = new Session();

        $notificationService = self::createStub(NotificationService::class);
        $notificationService->method('getAllActiveForCurrentUser')->willReturn([]);

        $container = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                ['r' => 'items/notifications'],
                [],
                [],
                [
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                    'HTTP_X_CSRF' => $csrfToken,
                    'HTTP_USER_AGENT' => self::USER_AGENT,
                    'REMOTE_ADDR' => self::REMOTE_ADDR,
                ]
            ),
            [
                Context::class => $session,
                NotificationService::class => $notificationService,
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertFalse($session->isLoggedIn());
        self::assertFalse($session->getAuthCompleted());

        /** @var Response $response */
        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());

        $decoded = json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(10, $decoded['status']);

        $signIn = $this->requestAuthPage('login/index');
        self::assertStringContainsString('You have been signed out due to inactivity.', (string)$signIn->body());
        self::assertStringContainsString('sp-alert--warning', (string)$signIn->body());
    }

    #[Test]
    public function logoutInvalidatesThePreviousSessionAndShowsFeedbackOnce(): void
    {
        $this->seedPersistedSession(time());
        $previousId = session_id();

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('notify')->with('logout', self::isInstanceOf(Event::class));
        $logout = $this->requestAuthPage('login/logout', [], [EventDispatcherInterface::class => $events]);
        self::assertSame(302, $logout->code());
        self::assertSame('', (string)$logout->body());
        self::assertNotSame($previousId, session_id());
        $anonymousId = session_id();

        session_id($previousId);
        $oldSession = new Session();
        $oldSession->initialize();
        self::assertFalse($oldSession->isLoggedIn());
        self::assertFalse($oldSession->getAuthCompleted());
        Session::close();

        session_id($anonymousId);
        $signIn = $this->requestAuthPage('login/index');
        self::assertStringContainsString('You have been signed out.', (string)$signIn->body());
        self::assertStringContainsString('sp-alert--info', (string)$signIn->body());

        $reloaded = $this->requestAuthPage('login/index', ['loggedOut' => '1']);
        self::assertStringNotContainsString('session-end-notice', (string)$reloaded->body());
    }

    #[Test]
    public function forcedLogoutOfAnActiveSessionUsesTheGenericWarning(): void
    {
        $this->seedPersistedSession(time());

        $logout = $this->requestAuthPage('login/logout', ['forced' => '1']);
        self::assertSame(302, $logout->code());

        $signIn = $this->requestAuthPage('login/index');
        self::assertStringContainsString('Your session has ended. Sign in again to continue.', (string)$signIn->body());
        self::assertStringContainsString('sp-alert--warning', (string)$signIn->body());
    }

    #[Test]
    public function encryptedLogoutUsesFreshAnonymousSessionDespiteIncomingCookie(): void
    {
        $handler = new CryptSessionHandler(Key::createNewRandomKey(), new Crypt(), new \SessionHandler());
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('notify')->with('logout', self::isInstanceOf(Event::class));
        $definitions = [SessionHandlerInterface::class => $handler];
        session_set_save_handler($handler);
        $this->seedPersistedSession(time());
        self::assertTrue(CryptSessionHandler::$isSecured);
        $previousId = session_id();
        $cookie = session_name();
        $_COOKIE[$cookie] = $previousId;
        self::assertSame(302, $this->requestAuthPage('login/logout', [], $definitions + [
            EventDispatcherInterface::class => $events,
        ])->code());
        $feedbackId = session_id();
        self::assertTrue($feedbackId !== '' && $feedbackId !== $previousId, 'Feedback must use a fresh session ID');

        $_COOKIE[$cookie] = $previousId;
        session_id($previousId);
        $oldSession = new Session();
        $oldSession->initialize();
        self::assertFalse($oldSession->isLoggedIn());
        self::assertArrayNotHasKey('webSessionEndNotice', $_SESSION);
        Session::close();

        $_COOKIE[$cookie] = $feedbackId;
        session_id($feedbackId);
        $signIn = $this->requestAuthPage('login/index', [], $definitions);
        self::assertTrue(str_contains((string)$signIn->body(), 'You have been signed out.'));
        unset($_COOKIE[$cookie]);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function logoutHandlesFailedDeletionWithoutReusingOldSession(bool $failWrite): void
    {
        $handler = new class extends \SessionHandler {
            public bool $failDelete = false;
            public bool $failWrite = false;
            public bool $destroyAttempted = false;
            public bool $fallbackWriteAttempted = false;

            public function destroy(string $id): bool
            {
                $this->destroyAttempted = true;

                return !$this->failDelete && parent::destroy($id);
            }

            public function write(string $id, string $data): bool
            {
                if ($this->failDelete && $this->destroyAttempted) {
                    $this->fallbackWriteAttempted = true;
                }

                return !$this->failWrite && parent::write($id, $data);
            }
        };
        session_set_save_handler($handler);
        $this->seedPersistedSession(time());
        $previousId = session_id();
        $handler->failDelete = true;
        $handler->failWrite = $failWrite;
        $_COOKIE[session_name()] = $previousId;

        // PHP warns when the save handler rejects destruction. The route handles
        // the resulting invalidation failure after trying its fallback write.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $logout = $this->requestAuthPage('login/logout', [], [SessionHandlerInterface::class => $handler]);
        } finally {
            restore_error_handler();
        }

        self::assertTrue($handler->destroyAttempted);
        self::assertTrue($handler->fallbackWriteAttempted);
        $headers = array_change_key_case($logout->headers()->all(), CASE_LOWER);
        $feedbackId = session_id();
        if ($failWrite) {
            self::assertSame(500, $logout->code());
            self::assertArrayNotHasKey('location', $headers);
            self::assertArrayNotHasKey('webSessionEndNotice', $_SESSION);
            self::assertFalse(str_contains((string)$logout->body(), 'You have been signed out.'));
        } else {
            self::assertSame(302, $logout->code());
            self::assertTrue($feedbackId !== '' && $feedbackId !== $previousId, 'Feedback must use a fresh session ID');
        }

        $handler->failDelete = false;
        $handler->failWrite = false;
        session_id($previousId);
        $oldSession = new Session();
        $oldSession->initialize();
        if (!$failWrite) {
            self::assertFalse($oldSession->isLoggedIn());
            self::assertArrayNotHasKey('webSessionEndNotice', $_SESSION);
        }
        session_destroy();
        if (!$failWrite) {
            session_id($feedbackId);
            $signIn = $this->requestAuthPage('login/index', [], [SessionHandlerInterface::class => $handler]);
            self::assertTrue(str_contains((string)$signIn->body(), 'You have been signed out.'));
        }
        unset($_COOKIE[session_name()]);
    }

    private function requestAuthPage(string $route, array $query = [], array $definitions = []): Response
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => $route] + $query, [], [], [
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
            ]),
            [Context::class => new Session()] + $definitions
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        return $container->get(Response::class);
    }

    #[Test]
    public function activeSessionOnNoSessionActivityEndpointDoesNotExtendLastActivity(): void
    {
        $lastActivity = time() - 100;
        $csrfToken = $this->seedPersistedSession($lastActivity);
        $session = new Session();

        $notificationService = self::createStub(NotificationService::class);
        $notificationService->method('getAllActiveForCurrentUser')->willReturn([]);

        $container = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                ['r' => 'items/notifications'],
                [],
                [],
                [
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                    'HTTP_X_CSRF' => $csrfToken,
                    'HTTP_USER_AGENT' => self::USER_AGENT,
                    'REMOTE_ADDR' => self::REMOTE_ADDR,
                ]
            ),
            [
                Context::class => $session,
                NotificationService::class => $notificationService,
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertTrue($session->isLoggedIn());
        self::assertSame($lastActivity, $session->getLastActivity());

        /** @var Response $response */
        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());

        $decoded = json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $decoded['status']);
    }

    #[Test]
    public function expiredSessionOnPostRequestResetsContextBeforeCsrfCheck(): void
    {
        $this->seedPersistedSession(time() - self::SESSION_TIMEOUT - 10);
        $session = new Session();

        $container = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveDelete/100'],
                [],
                [],
                [
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                    'HTTP_USER_AGENT' => self::USER_AGENT,
                    'REMOTE_ADDR' => self::REMOTE_ADDR,
                ]
            ),
            [Context::class => $session]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertFalse($session->isLoggedIn());
        self::assertNull($session->getCSRF());

        /** @var Response $response */
        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());

        $decoded = json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(10, $decoded['status']);
    }

    #[Test]
    public function enablingMandatoryTotpPolicyInvalidatesActingAdminAndOtherWebSession(): void
    {
        $policy = new class implements \SP\Domain\Totp\Ports\TotpPolicyRepository {
            public \SP\Domain\Totp\Dtos\TotpPolicyState $state;

            public function __construct()
            {
                $this->state = new \SP\Domain\Totp\Dtos\TotpPolicyState(false, null);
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
                    $command->mandatory ? 'policy-gen-enabled' : $this->state->sessionGeneration,
                );

                return new \SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult($this->state, $changed);
            }
        };

        // 1. Seed a pre-existing authenticated session for another user.
        session_id('');
        $this->seedPersistedSession(time(), isAdminApp: false);
        $otherSessionId = (string)session_id();
        self::assertNotSame('', $otherSessionId);

        // 2. Seed the acting application administrator's session.
        session_id('');
        $adminCsrf = $this->seedPersistedSession(time(), isAdminApp: true);
        $adminSessionId = (string)session_id();
        self::assertNotSame('', $adminSessionId);
        self::assertNotSame($otherSessionId, $adminSessionId);

        // 3. Admin enables mandatory TOTP via configGeneral/save over HTTPS.
        session_id($adminSessionId);
        $adminSession = new Session();
        $params = [
            'site_lang' => 'en_US',
            'site_theme' => 'material-blue',
            'session_timeout' => 300,
            'app_url' => 'https://example.test',
            'https_enabled' => true,
            'debug_enabled' => false,
            'maintenance_enabled' => false,
            'check_updates_enabled' => false,
            'check_notices_enabled' => false,
            'encrypt_session_enabled' => false,
            'log_enabled' => true,
            'syslog_enabled' => false,
            'syslog_remote_enabled' => false,
            'syslog_remote_server' => '',
            'syslog_remote_port' => 0,
            'log_events' => [],
            'proxy_enabled' => false,
            'proxy_server' => '',
            'proxy_port' => 0,
            'proxy_user' => '',
            'proxy_pass' => '',
            'authbasic_enabled' => false,
            'authbasic_autologin_enabled' => false,
            'authbasic_domain' => '',
            'sso_default_group' => 1,
            'sso_default_profile' => 1,
            'totp_policy_present' => '1',
            'totp_mandatory_enabled' => 'on',
        ];
        $configData = self::createConfiguredStub(
            \SP\Domain\Config\Ports\ConfigDataInterface::class,
            array_merge($this->getConfigData(), ['getSiteLang' => 'en_US'])
        );
        $configService = self::createStub(\SP\Domain\Config\Ports\ConfigFileService::class);
        $configService->method('getConfigData')->willReturn($configData);

        $adminContainer = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'configGeneral/save'], $params, [], [
                'HTTPS' => 'on',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => $adminCsrf,
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
            ]),
            [
                Context::class => $adminSession,
                \SP\Domain\Totp\Ports\WebTotpRecoveryRepository::class => self::createConfiguredStub(
                    \SP\Domain\Totp\Ports\WebTotpRecoveryRepository::class,
                    ['enabledSessionState' => new \SP\Domain\Totp\Dtos\WebSessionState(null, true, false)]
                ),
                \SP\Domain\Config\Ports\ConfigFileService::class => $configService,
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );
        ob_start();
        try {
            self::runApp($adminContainer);
            $saveOutput = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
        Session::close();

        $decoded = json_decode($saveOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $decoded['status'], $saveOutput);
        self::assertSame('index.php?r=login/index', $decoded['data']['url']);
        self::assertFalse($adminSession->isLoggedIn());
        self::assertSame('policy-gen-enabled', $policy->policySessionGeneration());

        // 4. The other user's pre-existing session fails its next request due to policy generation mismatch.
        session_id($otherSessionId);
        $otherSession = new Session();
        $otherContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/index'], [], [], [
                'HTTP_USER_AGENT' => self::USER_AGENT,
                'REMOTE_ADDR' => self::REMOTE_ADDR,
            ]),
            [
                Context::class => $otherSession,
                \SP\Domain\Totp\Ports\TotpPolicyRepository::class => $policy,
            ]
        );
        ob_start();
        try {
            self::runApp($otherContainer);
        } finally {
            ob_end_clean();
        }
        Session::close();

        self::assertFalse($otherSession->isLoggedIn());
        self::assertFalse($otherSession->getAuthCompleted());

        /** @var Response $otherResponse */
        $otherResponse = $otherContainer->get(Response::class);
        $headers = array_change_key_case($otherResponse->headers()->all(), CASE_LOWER);
        self::assertSame(403, $otherResponse->code());
        self::assertSame('1', (string)($headers['x-syspass-access-denied'] ?? ''));

        $signIn = $this->requestAuthPage('login/index');
        self::assertTrue(str_contains((string)$signIn->body(), 'Your session has ended. Sign in again to continue.'));
    }

    private function seedPersistedSession(int $lastActivity, bool $isAdminApp = false): string
    {
        $csrfToken = Hash::signMessage(
            sha1(sprintf('%s%s', self::USER_AGENT, self::REMOTE_ADDR)),
            $this->passwordSalt
        );

        $session = new Session();
        $session->initialize();

        $preferences = UserDataGenerator::factory()->buildUserPreferencesData();
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData())
            ->mutate(['preferences' => $preferences, 'isAdminApp' => $isAdminApp]);

        $session->setUserData($userDto);
        $session->setUserProfile($this->getUserProfile());
        $session->setAuthCompleted(true);
        $session->setTotpRecoveryEnabledAtLogin(true);
        $session->setSessionTimeout(self::SESSION_TIMEOUT);
        $session->setSidStartTime(time());
        $session->setLastActivity($lastActivity);
        $session->setCSRF($csrfToken);

        Session::close();

        return $csrfToken;
    }
}
