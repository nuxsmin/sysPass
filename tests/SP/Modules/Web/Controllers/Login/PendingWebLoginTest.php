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

namespace SP\Tests\Modules\Web\Controllers\Login;

use Defuse\Crypto\Key;
use Klein\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use SessionHandler;
use SessionHandlerInterface;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Crypt\CryptSessionHandler;
use SP\Core\Crypt\Session as CryptSession;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Ports\LoginMasterPassService;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Auth\Providers\Ldap\LdapAuthData;
use SP\Domain\Auth\Services\LoginStatus;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Modules\Web\Controllers\Login\PendingLoginPolicy;
use SP\Modules\Web\Controllers\Login\WebLoginSession;
use SP\Tests\IntegrationTestCase;

#[Group('integration')]
#[RunTestsInSeparateProcesses]
final class PendingWebLoginTest extends IntegrationTestCase
{
    #[TestWith([AuthType::Database])]
    #[TestWith([AuthType::Ldap])]
    #[TestWith([AuthType::Browser])]
    #[TestWith([AuthType::Browser, false])]
    #[TestWith([AuthType::Browser, true, true])]
    #[TestWith([AuthType::Browser, true, 'native'])]
    #[TestWith([AuthType::Browser, true, 'conflicting'])]
    #[TestWith([AuthType::Browser, true, 'password'])]
    #[TestWith([AuthType::Ldap, true, false, false])]
    #[TestWith([AuthType::Browser, true, false, false])]
    #[TestWith([AuthType::Ldap, true, false, true, true])]
    #[TestWith([AuthType::Browser, true, false, true, true])]
    #[TestWith([AuthType::Ldap, true, false, true, false, true])]
    public function testPrimaryProvidersUseWebSessionBoundary(
        AuthType $provider,
        bool $requiresChallenge = true,
        bool|string $untrustedHeader = false,
        bool $existingUser = true,
        bool $identityChanged = false,
        bool $credentialChanged = false,
    ): void
    {
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLdapEnabled' => $provider === AuthType::Ldap,
            'isAuthBasicEnabled' => $provider === AuthType::Browser,
            'isAuthBasicAutoLoginEnabled' => $provider === AuthType::Browser,
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $user = new UserModel([
            'id' => 7,
            'login' => 'synthetic-user',
            'userProfileId' => 1,
            'pass' => Hash::hashKey('synthetic-password'),
        ]);
        $users = $this->createMock(UserService::class);
        $resolvedUser = match (true) {
            $identityChanged => $user->mutate(['id' => 8]),
            $credentialChanged => $user->mutate(['pass' => Hash::hashKey('new-password')]),
            default => $user,
        };
        $users->method('getByLogin')->with('synthetic-user')->willReturn($user, $resolvedUser);
        $users->method('checkExistsByLogin')->willReturn($existingUser);
        $users->method('updateOnLogin')->willReturn(1);
        $users->expects($existingUser ? self::never() : self::once())->method('createOnLogin')->willReturn(7);
        $users->expects($requiresChallenge ? self::never() : self::once())->method('updateLastLoginById');
        $profiles = self::createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn(new UserProfile(['id' => 1, 'profile' => '{}']));
        $ldap = self::createStub(LdapAuthService::class);
        $ldap->method('authenticate')->willReturn((new LdapAuthData(true))->success());
        $session = new Session();
        $keyLoader = $this->createMock(LoginMasterPassService::class);
        $keyLoader->expects($requiresChallenge ? self::never() : self::once())->method('loadMasterPass')
            ->willReturnCallback(static function () use ($session): void {
                CryptSession::saveSessionKey('synthetic master key', $session);
            });
        $policy = $this->createMock(PendingLoginPolicy::class);
        $denied = $untrustedHeader || $identityChanged || $credentialChanged;
        $policy->expects($denied || !$requiresChallenge ? self::never() : self::once())
            ->method('requiredStep')->with(7, $provider)->willReturn(PendingLoginStep::Challenge);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        if ($untrustedHeader === true) {
            $server['HTTP_XAUTHORIZATION'] = 'Basic ' . base64_encode('synthetic-user:synthetic-password');
        } elseif ($provider === AuthType::Browser) {
            $server['PHP_AUTH_USER'] = 'synthetic-user';
            $server['REMOTE_USER'] = match ($untrustedHeader) {
                'native' => '',
                'conflicting' => 'other-user',
                default => 'synthetic-user',
            };
            $server['PHP_AUTH_PW'] = 'synthetic-password';
        }
        $request = self::buildRequest(
            'post',
            'index.php',
            ['r' => 'login/login'],
            match (true) {
                $untrustedHeader === 'password' => ['user' => 'synthetic-user', 'pass' => 'different-password'],
                $provider === AuthType::Browser => [],
                default => ['user' => 'synthetic-user', 'pass' => 'synthetic-password'],
            },
            [],
            $server,
        );
        $definitions = [
            Context::class => $session,
            \SessionHandlerInterface::class => null,
            ConfigFileService::class => $configFile,
            UserService::class => $users,
            UserProfileService::class => $profiles,
            LdapAuthService::class => $ldap,
            LoginMasterPassService::class => $keyLoader,
        ];
        if ($requiresChallenge) {
            $definitions[PendingLoginPolicy::class] = $policy;
        }
        $container = $this->buildContainer($request, $definitions);

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        $response = $container->get(Response::class);
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        if ($denied) {
            self::assertSame('ERROR', $body['status']);
            self::assertFalse($session->isLoggedIn());
            self::assertNull($session->getPendingLogin());
            return;
        }

        self::assertSame('OK', $body['status'], (string)$response->body());
        if (!$requiresChallenge) {
            self::assertTrue($session->isLoggedIn());
            self::assertTrue($session->getAuthCompleted());
            self::assertNotEmpty($session->getCSRF());
            self::assertSame('synthetic master key', CryptSession::getSessionKey($session));
            Session::close();
            $accounts = $this->createMock(AccountService::class);
            $accounts->expects(self::never())->method('isVisible');
            self::assertSame(500, $this->dispatch('account/requestAccess/1', [AccountService::class => $accounts], 'post'));
            return;
        }

        self::assertSame($provider, $session->getPendingLogin()?->provider);
        self::assertFalse($session->isLoggedIn());
        self::assertNull($session->getVault());
        self::assertStringNotContainsString('synthetic-password', session_encode());
    }

    #[TestWith(['account/requestAccess/1', 403])]
    #[TestWith(['bootstrap/getEnvironment', 403])]
    #[TestWith(['login/login', 403])]
    #[TestWith(['login/enrollment', 403])]
    #[TestWith(['login/challenge', 200])]
    public function testPendingChallengeDispatch(string $route, int $code): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        self::assertFalse($session->isLoggedIn());
        self::assertFalse($session->getAuthCompleted());
        self::assertNull($session->getVault());
        self::assertNull($session->getTemporaryMasterPass());
        self::assertNull($session->getUserProfile());
        self::assertSame(7, $session->getPendingLogin()->userId);
        Session::close();

        self::assertSame($code, $this->dispatch($route));
    }

    public function testPendingEnrollmentCanLogOut(): void
    {
        $session = $this->beginPending(PendingLoginStep::Enrollment);
        $oldId = session_id();
        Session::close();

        self::assertSame(200, $this->dispatch('login/enrollment'));
        self::assertSame(403, $this->dispatch('login/challenge'));
        self::assertSame(302, $this->dispatch('login/logout'));

        session_id($oldId);
        self::assertSame(403, $this->dispatch('login/enrollment'));
    }

    public function testCompletionRotatesIdAndTransfersVault(): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        $oldId = session_id();
        $pending = $session->getPendingLogin();
        $writes = 0;
        $result = (new WebLoginSession($session))->completePending(
            $pending,
            7,
            AuthType::Database,
            static function (callable $defer) use ($session, $oldId, &$writes): void {
                CryptSession::saveSessionKey('synthetic master key', $session);
                self::assertStringNotContainsString('SP\\Domain\\Core\\Crypt\\Vault', session_encode());
                $defer(static function () use ($session, $oldId, &$writes): void {
                    self::assertNotSame($oldId, session_id());
                    self::assertFalse($session->getAuthCompleted());
                    $writes++;
                });
            },
            function () use ($session): LoginResponseDto {
                self::assertFalse($session->getAuthCompleted());
                $session->setUserData($this->getUserDataDto());

                return new LoginResponseDto(LoginStatus::OK);
            },
        );

        self::assertSame(LoginStatus::OK, $result->getStatus());
        self::assertSame(1, $writes);
        $newId = session_id();
        self::assertNotSame($oldId, $newId);
        self::assertNull($session->getPendingLogin());
        Session::close();

        session_id($oldId);
        $old = new Session();
        $old->initialize();
        self::assertFalse($old->getAuthCompleted());
        self::assertFalse($old->isLoggedIn());
        self::assertNull($old->getVault());
        self::assertNull($old->getPendingLogin());
        SessionLifecycleHandler::destroyIfActive();

        session_id($oldId);
        $accounts = $this->createMock(AccountService::class);
        $accounts->expects(self::never())->method('isVisible');
        $this->dispatch('account/requestAccess/1', [AccountService::class => $accounts]);

        session_id($newId);
        $completed = new Session();
        $completed->initialize();
        self::assertTrue($completed->getAuthCompleted());
        self::assertTrue($completed->isLoggedIn());
        self::assertSame('synthetic master key', CryptSession::getSessionKey($completed));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFailedTransitionCannotBeRetriedWithTheOldPendingState(bool $rotationFails): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        $pending = $session->getPendingLogin();
        $oldId = session_id();
        $webLogin = new WebLoginSession($session);

        try {
            $webLogin->completePending(
                $pending,
                7,
                AuthType::Database,
                static function (callable $defer) use ($session, $rotationFails): void {
                    $defer(static fn() => self::fail('A failed transition attempted to persist the wrapper'));
                    if ($rotationFails) {
                        CryptSession::saveSessionKey('synthetic master key', $session);
                        echo 'Headers already sent';
                        ob_flush();
                    } else {
                        $invalidVault = self::createStub(VaultInterface::class);
                        $invalidVault->method('getData')->willReturn('synthetic master key');
                        $session->setVault($invalidVault);
                    }
                },
                static fn() => self::fail('A failed rotation reached User session loading'),
            );
            self::fail('The transition reported success');
        } catch (SPException) {
            self::assertFalse($session->getAuthCompleted());
            self::assertFalse($session->isLoggedIn());
            self::assertNull($session->getVault());
            self::assertNull($session->getPendingLogin());
        }

        if (!$rotationFails) {
            self::assertNotSame($oldId, session_id());
            session_id($oldId);
            $session = new Session();
            $session->initialize();
            $webLogin = new WebLoginSession($session);
            self::assertNull($session->getPendingLogin());
        }

        $this->expectException(SPException::class);
        $webLogin->completePending(
            $pending,
            7,
            AuthType::Database,
            static fn() => self::fail('A retry reached session preparation'),
            static fn() => self::fail('A retry reached User session loading'),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSessionHandlerFailureDoesNotGrantSessionAuthority(bool $failWrite): void
    {
        $handler = new class extends SessionHandler {
            public bool $failDestroy = false;
            public bool $failWrite = false;

            public function write(string $id, string $data): bool
            {
                return !$this->failWrite && parent::write($id, $data);
            }

            public function destroy(string $id): bool
            {
                if ($this->failDestroy) {
                    return false;
                }

                return parent::destroy($id);
            }
        };
        $session = $this->beginPending(
            PendingLoginStep::Challenge,
            new CryptSessionHandler(Key::createNewRandomKey(), new Crypt(), $handler),
        );
        $id = session_id();
        Session::close();
        $session = new Session();
        $session->initialize();
        $pending = $session->getPendingLogin();
        $handler->failDestroy = true;
        $handler->failWrite = $failWrite;

        try {
            @(new WebLoginSession($session))->completePending(
                $pending,
                7,
                AuthType::Database,
                static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                static fn() => self::fail('A failed session handler reached User session loading'),
            );
            self::fail('The failed session handler reported success');
        } catch (SPException $e) {
            self::assertSame(
                $failWrite ? 'Session cannot be invalidated' : 'Session cannot be regenerated',
                $e->getMessage()
            );
            self::assertFalse($session->getAuthCompleted());
            self::assertNull($session->getVault());
        }

        $handler->failWrite = false;
        $handler->failDestroy = false;
        session_id($id);
        $reopened = new Session();
        $reopened->initialize();
        self::assertFalse($reopened->isLoggedIn());
        self::assertFalse($reopened->getAuthCompleted());
        self::assertNull($reopened->getVault());
        if (!$failWrite) {
            self::assertNull($reopened->getPendingLogin());
        }
    }

    private function beginPending(PendingLoginStep $step, ?SessionHandlerInterface $handler = null): Session
    {
        $session = new Session($handler);
        $session->initialize();
        $policy = self::createStub(PendingLoginPolicy::class);
        $policy->method('requiredStep')->willReturn($step);
        $result = (new WebLoginSession($session, $policy))->afterPrimary(
            7,
            AuthType::Database,
            static fn() => self::fail('A pending login attempted to load the master key'),
            static fn() => self::fail('A pending login attempted to load the User session'),
        );
        self::assertSame(LoginStatus::PENDING, $result->getStatus());

        return $session;
    }

    private function dispatch(string $route, array $definitions = [], string $method = 'get'): int
    {
        $container = $this->buildContainer(
            self::buildRequest($method, 'index.php', ['r' => $route]),
            $definitions + [Context::class => new Session(), SessionHandlerInterface::class => null],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }

        return (int)$container->get(Response::class)->code();
    }

    protected function tearDown(): void
    {
        SessionLifecycleHandler::destroyIfActive();
        parent::tearDown();
    }
}
