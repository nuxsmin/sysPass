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

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use ParagonIE\ConstantTime\Base32;
use Defuse\Crypto\Key;
use GuzzleHttp\ClientInterface;
use Klein\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use SessionHandler;
use SessionHandlerInterface;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Context\TotpDisableConfirmation;
use SP\Core\Crypt\CryptSessionHandler;
use SP\Core\Crypt\Session as CryptSession;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Ports\LoginMasterPassService;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Ports\LoginService;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Auth\Providers\Ldap\LdapAuthData;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Auth\Services\LoginStatus;
use SP\Domain\User\Ports\UserMasterPassService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Modules\Web\Controllers\Login\LocalTotpChallenge;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Dtos\WebSessionState;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpPolicyState;
use SP\Domain\Auth\Ports\CurrentPasswordVerification;
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpAdministratorEnrollmentRequirement;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\TotpSelfEnrollment;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpAdministratorReset;
use SP\Domain\Totp\Ports\TotpEnrollmentDisable;
use SP\Domain\Totp\Ports\TotpAdministratorCodeRevocation;
use SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Modules\Web\Controllers\Login\PendingLoginPolicy;
use SP\Modules\Web\Controllers\Login\RecoveryPendingLoginPolicy;
use SP\Modules\Web\Controllers\Login\WebLoginSession;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
#[RunTestsInSeparateProcesses]
final class PendingWebLoginTest extends IntegrationTestCase
{
    #[TestWith([AuthType::Database])]
    #[TestWith([AuthType::Ldap])]
    #[TestWith([AuthType::Ldap, false, false, false])]
    #[TestWith([AuthType::Ldap, false, false, false, false, false, null, true])]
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
    #[TestWith([AuthType::Ldap, true, false, true, false, false, LoginStatus::OLD_PASS_REQUIRED])]
    #[TestWith([AuthType::Browser, true, false, true, false, false, LoginStatus::INVALID_MASTER_PASS])]
    public function testPrimaryProvidersUseWebSessionBoundary(
        AuthType $provider,
        bool $requiresChallenge = true,
        bool|string $untrustedHeader = false,
        bool $existingUser = true,
        bool $identityChanged = false,
        bool $credentialChanged = false,
        ?LoginStatus $unlockPrompt = null,
        bool $ldapDatabaseFallback = false,
    ): void
    {
        $firstLdapSignIn = $provider === AuthType::Ldap && !$requiresChallenge && !$existingUser;
        $persistedMasterPasswordTimestamp = 0;
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLdapEnabled' => $provider === AuthType::Ldap,
            'isLdapDatabaseEnabled' => $ldapDatabaseFallback,
            'isAuthBasicEnabled' => $provider === AuthType::Browser,
            'isAuthBasicAutoLoginEnabled' => $provider === AuthType::Browser,
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $user = new UserModel([
            'id' => 7,
            'login' => 'synthetic-user',
            'userProfileId' => 1,
            'lastUpdateMPass' => 0,
            'isLdap' => $provider === AuthType::Ldap,
            'pass' => Hash::hashKey('synthetic-password'),
        ]);
        $users = $this->createMock(UserService::class);
        $resolvedUser = match (true) {
            $identityChanged => $user->mutate(['id' => 8]),
            $credentialChanged => $user->mutate(['pass' => Hash::hashKey('new-password')]),
            default => $user,
        };
        $users->method('getByLogin')->with('synthetic-user')->willReturn($user, $resolvedUser);
        $users->method('getById')->willReturnCallback(static function () use ($user, &$persistedMasterPasswordTimestamp): UserModel {
            return $user->mutate(['lastUpdateMPass' => $persistedMasterPasswordTimestamp]);
        });
        $users->method('checkExistsByLogin')->willReturn($existingUser);
        $users->method('updateOnLogin')->willReturn(1);
        $users->expects($existingUser ? self::never() : self::once())->method('createOnLogin')->willReturn(7);
        $users->expects($requiresChallenge ? self::never() : self::once())->method('updateLastLoginById');
        $profiles = self::createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn(new UserProfile(['id' => 1, 'profile' => '{}']));
        $ldap = self::createStub(LdapAuthService::class);
        $ldap->method('authenticate')->willReturn((new LdapAuthData(!$ldapDatabaseFallback))->success());
        $session = new Session();
        $keyLoader = $this->createMock(LoginMasterPassService::class);
        $keyLoader->expects($requiresChallenge && $unlockPrompt === null ? self::never() : self::once())->method('loadMasterPass')
            ->willReturnCallback(static function ($login, $user, ?callable $defer) use (
                $session, $unlockPrompt, $firstLdapSignIn, &$persistedMasterPasswordTimestamp
            ): void {
                if ($unlockPrompt !== null) {
                    throw AuthException::info('Synthetic unlock prompt', null, $unlockPrompt->value);
                }
                CryptSession::saveSessionKey('synthetic master key', $session);
                if ($firstLdapSignIn) {
                    $defer(static function () use (&$persistedMasterPasswordTimestamp): void {
                        $persistedMasterPasswordTimestamp = 1_700_000_000;
                    });
                }
            });
        $policy = $this->createMock(PendingLoginPolicy::class);
        $denied = $untrustedHeader || $identityChanged || $credentialChanged;
        $policy->expects($denied || !$requiresChallenge ? self::never() : self::once())
            ->method('requiredStep')->with(7, $provider)
            ->willReturn($unlockPrompt === null ? PendingLoginStep::Challenge : PendingLoginStep::Enrollment);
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
        if ($unlockPrompt !== null) {
            $definitions['webTotpRecoveryEnabled'] = true;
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
        if ($unlockPrompt !== null) {
            self::assertSame('ERROR', $body['status']);
            self::assertSame($unlockPrompt->value, $body['data']['loginStatus']);
            self::assertNull($session->getPendingLogin());
            self::assertNull($session->getVault());
            return;
        }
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
            if ($firstLdapSignIn) {
                self::assertSame(1_700_000_000, $persistedMasterPasswordTimestamp);
                self::assertSame($persistedMasterPasswordTimestamp, $session->getUserData()->lastUpdateMPass);
            }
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLdapTimestampReadbackFailureAllowsFreshSignIn(bool $lookupThrows): void
    {
        $user = new UserModel([
            'id' => 7,
            'login' => 'synthetic-user',
            'userProfileId' => 1,
            'isLdap' => true,
            'lastUpdateMPass' => 0,
            'pass' => Hash::hashKey('synthetic-password'),
        ]);
        $configData = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLdapEnabled' => true,
            'isLdapDatabaseEnabled' => false,
        ]));
        $config = self::createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);
        $profiles = self::createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn(new UserProfile(['id' => 1, 'profile' => '{}']));
        $ldap = self::createStub(LdapAuthService::class);
        $ldap->method('authenticate')->willReturn((new LdapAuthData(true))->success());
        $users = $this->createMock(UserService::class);
        $users->method('getByLogin')->with('synthetic-user')->willReturnCallback(static function () use (&$user): UserModel {
            return $user;
        });
        $users->method('checkExistsByLogin')->willReturnOnConsecutiveCalls(false, true);
        $users->expects(self::once())->method('createOnLogin')->willReturn(7);
        $users->method('updateOnLogin')->willReturn(1);
        $lockHeld = false;
        $lock = $this->createMock(MasterPasswordRequestLock::class);
        $lock->expects(self::exactly(2))->method('acquire')->willReturnCallback(static function () use (&$lockHeld): void {
            self::assertFalse($lockHeld);
            $lockHeld = true;
        });
        $lock->expects(self::exactly(2))->method('release')->willReturnCallback(static function () use (&$lockHeld): void {
            self::assertTrue($lockHeld);
            $lockHeld = false;
        });
        $readbackLockHeld = null;
        $timestampAtReadback = null;
        $users->expects(self::once())->method('getById')->with(7)->willReturnCallback(
            static function () use (
                &$user, &$lockHeld, &$readbackLockHeld, &$timestampAtReadback, $lookupThrows
            ): UserModel {
                $readbackLockHeld = $lockHeld;
                $timestampAtReadback = $user->getLastUpdateMPass();
                if ($lookupThrows) {
                    throw SPException::error('Synthetic timestamp lookup failure');
                }

                return $user->mutate(['lastUpdateMPass' => null]);
            }
        );

        foreach ([false, true] as $retry) {
            $session = new Session();
            $keyLoader = $this->createMock(LoginMasterPassService::class);
            $keyLoader->expects(self::once())->method('loadMasterPass')->willReturnCallback(
                static function ($login, UserDto $loginUser, callable $defer) use (
                    $retry, $session, &$user, &$lockHeld
                ): void {
                    self::assertSame($retry ? 1_700_000_000 : 0, $loginUser->lastUpdateMPass);
                    CryptSession::saveSessionKey('synthetic master key', $session);
                    if (!$retry) {
                        $defer(static function () use (&$user, &$lockHeld): void {
                            self::assertTrue($lockHeld);
                            $user = $user->mutate(['lastUpdateMPass' => 1_700_000_000]);
                        });
                    }
                }
            );
            $container = $this->buildContainer(self::buildRequest(
                'post', 'index.php', ['r' => 'login/login'],
                ['user' => 'synthetic-user', 'pass' => 'synthetic-password'], [],
                ['REMOTE_ADDR' => '127.0.0.1'],
            ), [
                Context::class => $session,
                SessionHandlerInterface::class => null,
                ConfigFileService::class => $config,
                LdapAuthService::class => $ldap,
                UserService::class => $users,
                UserProfileService::class => $profiles,
                LoginMasterPassService::class => $keyLoader,
                MasterPasswordRequestLock::class => $lock,
            ]);

            ob_start();
            try {
                self::runApp($container);
                $response = $container->get(Response::class);
                $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($retry ? 'OK' : 'ERROR', $body['status'], (string)$response->body());
                self::assertFalse($lockHeld);
                self::assertSame($retry, $session->isLoggedIn());
                self::assertSame($retry, $session->getAuthCompleted());
                self::assertNull($session->getPendingLogin());
                if ($retry) {
                    self::assertSame(1_700_000_000, $session->getUserData()->lastUpdateMPass);
                    self::assertSame('synthetic master key', CryptSession::getSessionKey($session));
                } else {
                    self::assertTrue($readbackLockHeld);
                    self::assertSame(1_700_000_000, $timestampAtReadback);
                    self::assertNull($session->getVault());
                    self::assertSame(PHP_SESSION_NONE, session_status());
                    self::assertSame(1_700_000_000, $user->getLastUpdateMPass());
                }
            } finally {
                Session::close();
                ob_end_clean();
            }
        }
    }

    public function testPendingChallengeDeniesEvenSignedJavaScript(): void
    {
        $uri = new Uri('http://localhost/index.php');
        $uri->addParam('r', 'resource/js');
        $query = (string)parse_url($uri->getUriSigned($this->passwordSalt), PHP_URL_QUERY);

        [$code, $output] = $this->dispatchScript($query);
        self::assertSame(200, $code);
        self::assertStringContainsString('jQuery', $output);

        $this->beginPending(PendingLoginStep::Challenge)->setSessionTimeout(300);
        Session::close();

        [$code, $output] = $this->dispatchScript($query, [
            Context::class => new Session(),
            SessionHandlerInterface::class => null,
        ]);
        self::assertSame(403, $code);
        self::assertSame('', $output);
        self::assertSame(200, $this->dispatch('login/challenge'));
    }

    private function dispatchScript(string $query, array $definitions = []): array
    {
        parse_str($query, $params);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', $params, [], [], [
                'REMOTE_ADDR' => '127.0.0.1',
                'QUERY_STRING' => $query,
            ]),
            $definitions,
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
            Session::close();
        }

        return [$container->get(Response::class)->code(), $output];
    }

    #[TestWith(['account/requestAccess/1', 403])]
    #[TestWith(['index/index', 403])]
    #[TestWith(['resource/js', 403])]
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

    #[TestWith([PendingLoginStep::Challenge, 'login/challenge'])]
    #[TestWith([PendingLoginStep::Enrollment, 'login/enrollment'])]
    public function testLoginIndexRedirectsToThePendingStep(PendingLoginStep $step, string $route): void
    {
        // The configuration stub defaults to zero, so a clock tick would expire the session.
        $this->beginPending($step)->setSessionTimeout(300);
        Session::close();

        $response = $this->dispatchResponse('login/index');

        self::assertSame(302, (int)$response->code());
        self::assertSame('index.php?r=' . $route, $response->headers()->get('Location'));
        self::assertSame(200, $this->dispatch($route));
        self::assertSame(403, $this->dispatch('index/index'));
        self::assertSame(403, $this->dispatch('login/index', method: 'post'));
    }

    #[WithEnvironmentVariable('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED', '0')]
    #[TestWith(['index/index'])]
    #[TestWith(['login/challenge'])]
    public function testDisablingOptionalEnrollmentStillRejectsPreEnablementSessions(string $route): void
    {
        if ($route === 'login/challenge') {
            $session = $this->beginPending(PendingLoginStep::Challenge, recoveryEnabled: false);
        } else {
            $session = new Session();
            $session->initialize();
            (new WebLoginSession($session, self::createStub(UserService::class)))->afterPrimary(
                7,
                AuthType::Database,
                static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                function () use ($session): LoginResponseDto {
                    $session->setUserData($this->getUserDataDto()->mutate(['id' => 7]));
                    $session->setUserProfile($this->getUserProfile());

                    return new LoginResponseDto(LoginStatus::OK);
                },
            );
            self::assertTrue($session->getAuthCompleted());
        }
        Session::close();

        $reopened = new Session();
        self::assertSame(403, $this->dispatch($route, [Context::class => $reopened]));
        self::assertFalse($reopened->getAuthCompleted());
        self::assertNull($reopened->getPendingLogin());
        self::assertNull($reopened->getVault());
    }

    #[WithEnvironmentVariable('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED', '0')]
    #[TestWith([true, false, false, PendingLoginStep::Challenge])]
    #[TestWith([false, true, false, PendingLoginStep::Enrollment])]
    #[TestWith([false, false, true, PendingLoginStep::Enrollment])]
    public function testDisablingOptionalEnrollmentPreservesRequiredLoginSteps(
        bool $enrolled,
        bool $mandatory,
        bool $resetPending,
        PendingLoginStep $expected,
    ): void {
        $recovery = self::createStub(TotpRecoveryService::class);
        $recovery->method('resetMarker')->willReturn($resetPending ? random_bytes(16) : null);
        $recovery->method('hasEnrollment')->willReturn($enrolled);
        $recovery->method('hasActiveEnrollment')->willReturn($enrolled);
        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn($mandatory);
        $container = $this->buildContainer(self::buildRequest('get', 'index.php'), [
            TotpRecoveryService::class => $recovery,
            TotpPolicyRepository::class => $policy,
        ]);
        self::assertSame($expected, $container->get(PendingLoginPolicy::class)->requiredStep(
            7, AuthType::Database, static fn(callable $inspect): bool => $inspect()
        ));
    }

    #[TestWith([null])]
    #[TestWith([false])]
    public function testSessionAcceptedOnDisabledNodeIsDeniedOnEnabledNode(?bool $rolloutMarker): void
    {
        $session = new Session();
        $session->initialize();
        $session->setUserData($this->getUserDataDto()->mutate(['id' => 7]));
        $session->setUserProfile($this->getUserProfile());
        CryptSession::saveSessionKey('synthetic master key', $session);
        $session->setAuthCompleted(true);
        if ($rolloutMarker === null) {
            // Create a legacy session without going through the new login path.
            self::assertStringNotContainsString('totpRecoveryEnabledAtLogin', session_encode());
        } else {
            $session->setTotpRecoveryEnabledAtLogin($rolloutMarker);
        }
        $sessionId = session_id();
        Session::close();

        $disabledNode = new Session();
        self::assertSame(200, $this->dispatch('index/index', [
            Context::class => $disabledNode,
            'webTotpRecoveryEnabled' => false,
        ]));
        self::assertTrue($disabledNode->isLoggedIn());
        self::assertTrue($disabledNode->getAuthCompleted());
        self::assertSame($sessionId, session_id());

        $enabledNode = new Session();
        self::assertSame(403, $this->dispatch('index/index', [
            Context::class => $enabledNode,
            'webTotpRecoveryEnabled' => true,
        ]));
        self::assertFalse($enabledNode->isLoggedIn());
        self::assertFalse($enabledNode->getAuthCompleted());
        self::assertNull($enabledNode->getVault());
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

    #[TestWith([true])]
    #[TestWith([true, true])]
    #[TestWith([false])]
    #[TestWith([true, false, true])]
    #[TestWith([false, false, true])]
    public function testPendingTotpRendersABrowserForm(
        bool $https,
        bool $unlockRequired = false,
        bool $enrollment = false,
    ): void
    {
        $session = $this->beginPending($enrollment ? PendingLoginStep::Enrollment : PendingLoginStep::Challenge);
        $session->setPendingUnlockRequired($unlockRequired);
        $token = $session->getCSRF();
        Session::close();
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => $enrollment ? 'login/enrollment' : 'login/challenge'], [], [], [
                'REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html', 'HTTPS' => $https ? 'on' : 'off',
            ]),
            [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
                'webTotpRecoveryEnabled' => true,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $response = $container->get(Response::class);
        $body = (string)$response->body();
        self::assertStringStartsWith('text/html', $response->headers()->get('Content-Type'));
        self::assertSame('no-store', $response->headers()->get('Cache-Control'));
        if (!$enrollment) {
            self::assertFalse(str_contains($body, '<script'), 'The pending challenge must work without scripts.');
            self::assertSame("script-src 'none'", $response->headers()->get('Content-Security-Policy'));
        }
        if (!$https) {
            self::assertFalse(str_contains($body, '<form'), 'Insecure responses must omit the proof form.');
            self::assertFalse(str_contains($body, $token), 'Insecure responses must omit the CSRF token.');
            self::assertFalse(
                str_contains($body, 'Two-factor authentication is required for your account.'),
                'Insecure responses must omit setup guidance.',
            );
            self::assertFalse(
                str_contains($body, 'Enter the six-digit code from your authenticator app.'),
                'Insecure responses must omit challenge guidance.',
            );
            return;
        }

        self::assertTrue(str_contains($body, 'method="post"'), 'The form must use POST.');
        self::assertTrue(str_contains($body, $token), 'The secure form must include the CSRF token.');
        if ($enrollment) {
            self::assertTrue(
                str_contains(
                    $body,
                    'Two-factor authentication is required for your account. Set up an authenticator before you can access sysPass.',
                ),
                'Required enrollment must explain why setup comes before access.',
            );
            self::assertTrue(str_contains($body, 'value="start"'), 'The enrollment form must submit the start action.');
            self::assertTrue(str_contains($body, 'Set up a new authenticator'), 'The setup action must be visible.');
            self::assertFalse(str_contains($body, 'name="verificationCode"'), 'The setup entry must omit the challenge field.');
            return;
        }

        self::assertSame(1, substr_count($body, 'name="verificationCode"'));
        self::assertTrue(str_contains($body, '<select name="action">'), 'The challenge must offer a native method selector.');
        self::assertTrue(str_contains($body, '<option value="authenticator">'), 'The selector must offer authenticator codes.');
        self::assertTrue(str_contains($body, '<option value="recover">'), 'The selector must offer recovery codes.');
        self::assertTrue(str_contains($body, 'Two-factor verification'), 'The challenge heading must be present.');
        self::assertTrue(
            str_contains($body, 'aria-describedby="totp-authenticator-help totp-recovery-help"'),
            'The code input must reference both instructions.',
        );
        self::assertTrue(
            str_contains($body, 'id="totp-authenticator-help">Enter the six-digit code from your authenticator app.'),
            'Authenticator guidance must describe a six-digit code.',
        );
        self::assertTrue(
            str_contains(
                $body,
                'id="totp-recovery-help">For the recovery method, enter the full recovery code, including hyphens. '
                    . 'Each recovery code works once.',
            ),
            'Recovery guidance must explain the full single-use code.',
        );
        self::assertFalse(str_contains($body, 'Authenticator recovery'), 'The management heading must not appear on the challenge.');
        self::assertSame($unlockRequired, str_contains($body, 'name="oldpass"'));
        self::assertSame($unlockRequired, str_contains($body, 'name="mpass"'));
    }

    #[TestWith([true, true, true, false, false, PendingLoginStep::Challenge])]
    #[TestWith([true, true, false, false, false, null])]
    #[TestWith([true, false, false, false, false, null])]
    #[TestWith([true, false, false, false, true, PendingLoginStep::Enrollment])]
    #[TestWith([true, true, false, false, true, PendingLoginStep::Challenge])]
    #[TestWith([true, true, true, false, true, PendingLoginStep::Challenge])]
    #[TestWith([false, true, true, false, false, null])]
    #[TestWith([false, true, false, true, false, PendingLoginStep::Enrollment])]
    public function testEnrollmentPolicyUsesEffectiveState(
        bool $enabled,
        bool $hasEnrollment,
        bool $active,
        bool $resetPending,
        bool $mandatory,
        ?PendingLoginStep $expected,
    ): void {
        $recovery = self::createStub(TotpRecoveryService::class);
        $recovery->method('resetMarker')->willReturn($resetPending ? random_bytes(16) : null);
        $recovery->method('hasEnrollment')->willReturn($hasEnrollment);
        $recovery->method('hasActiveEnrollment')->willReturn($active);
        $totpPolicy = self::createStub(TotpPolicyRepository::class);
        $totpPolicy->method('isMandatory')->willReturn($mandatory);
        $policy = new RecoveryPendingLoginPolicy($recovery, $enabled, $totpPolicy);
        $checked = false;
        self::assertSame($expected, $policy->requiredStep(
            7,
            AuthType::Database,
            static function (callable $inspect) use (&$checked): bool {
                $checked = true;

                return $inspect();
            },
        ));
        self::assertSame($enabled && !$resetPending && $hasEnrollment && !$mandatory, $checked);
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, true, false, true, true, 'valid', true])]
    #[TestWith([true, false, false, false, false])]
    #[TestWith([true, true, false, false, true, 'denied'])]
    #[TestWith([true, true, false, false, true, 'unavailable'])]
    #[TestWith([true, true, false, false, true, 'ambiguous'])]
    #[TestWith([true, true, false, false, true, 'cookie-write-failed'])]
    public function testRecoveryRouteRequiresAdmissionAndCommitBeforeSession(
        bool $enabled,
        bool $admitted,
        bool $failedTransition,
        bool $useAuthenticator = false,
        bool $https = true,
        string $verification = 'valid',
        bool $browser = false,
    ): void {
        $ambiguousSave = $verification === 'ambiguous';
        $cookieWriteFails = $verification === 'cookie-write-failed';
        $checkReplay = $ambiguousSave || $cookieWriteFails;
        $handler = $checkReplay ? $this->sessionHandlerWithWriteFailure() : null;
        $savedSessionId = null;
        $lifecycle = $cookieWriteFails
            ? new SessionLifecycleHandler(static function () use (&$savedSessionId, $handler): bool {
                self::assertSame(PHP_SESSION_NONE, session_status());
                $savedSessionId = session_id();
                self::assertSame($savedSessionId, $handler->lastWrittenId);

                return false;
            })
            : new SessionLifecycleHandler();
        $pending = $this->beginPending(PendingLoginStep::Challenge, $handler);
        $token = $pending->getCSRF();
        $oldId = session_id();
        Session::close();

        $session = new Session();
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, false, false));
        $attempts = $checkReplay ? self::exactly(2) : ($enabled && $https ? self::once() : self::never());
        $state->expects($attempts)
            ->method('reserveAttempt')->with(7)->willReturn($admitted);
        $recovery = $this->createMock(TotpRecoveryRepository::class);
        $version = TotpRecoveryVersion::initial(7);
        $recovery->expects($checkReplay ? self::exactly(2) : ($admitted ? self::once() : self::never()))
            ->method('currentVersion')->with(7)->willReturn($version);
        $consumed = false;
        $code = 'v1-01-0123456789abcdef0123456789abcdef';
        $commit = static function () use ($session, &$consumed): bool {
            self::assertFalse($session->getAuthCompleted());
            if ($consumed) {
                return false;
            }
            $consumed = true;

            return true;
        };
        $recovery->expects($checkReplay ? self::exactly(2) : ($admitted && !$useAuthenticator ? self::once() : self::never()))
            ->method('consume')->with($version, $code)->willReturnCallback(
                static fn(): bool => match ($verification) {
                    'denied' => false,
                    'unavailable' => throw new \RuntimeException('synthetic verifier storage failure'),
                    default => $commit(),
                },
            );
        $enrollments = self::createStub(TotpEnrollmentRepository::class);
        $enrollments->method('find')->willReturn(new TotpEnrollment(7, true, 'synthetic seed bytes'));
        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturn(123);
        $state->expects($useAuthenticator ? self::once() : self::never())
            ->method('consumeTotpStep')->with($version, 123)->willReturnCallback($commit);
        $login = $this->createMock(LoginService::class);
        $login->expects($enabled && $https ? self::once() : self::never())->method('doLogin')->willReturnCallback(
            function (?string $from, callable $afterPrimary) use ($session, &$consumed, $failedTransition, $ambiguousSave, $handler): LoginResponseDto {
                return $afterPrimary(
                    7,
                    AuthType::Database,
                    static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                    function () use ($session, &$consumed, $failedTransition, $ambiguousSave, $handler): LoginResponseDto {
                        self::assertTrue($consumed);
                        self::assertFalse($session->getAuthCompleted());
                        if ($failedTransition) {
                            throw new \RuntimeException('synthetic session failure');
                        }
                        $session->setUserData($this->getUserDataDto()->mutate(['id' => 7]));
                        if ($ambiguousSave) {
                            $handler->throwOnSave = true;
                            $handler->throwOnReopen = true;
                        }

                        return new LoginResponseDto(LoginStatus::OK, 'index.php');
                    },
                );
            }
        );
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'login/challenge'],
                $useAuthenticator ? ['action' => 'authenticator', 'totpCode' => '123456']
                    : ['action' => 'recover', 'recoveryCode' => $code],
                [], [
                    'HTTP_X_CSRF' => $token,
                    'HTTPS' => $https ? 'on' : 'off',
                    'HTTP_ACCEPT' => $browser ? 'text/html' : 'application/json',
                ]),
            [
                Context::class => $session,
                SessionHandlerInterface::class => $handler,
                SessionLifecycleHandler::class => $lifecycle,
                LoginService::class => $login,
                WebTotpRecoveryRepository::class => $state,
                TotpRecoveryRepository::class => $recovery,
                TotpEnrollmentRepository::class => $enrollments,
                TotpSeedConfirmation::class => $confirmation,
                'webTotpRecoveryEnabled' => $enabled,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }

        $response = $container->get(Response::class);
        $committed = $admitted && ($verification === 'valid' || $checkReplay);
        $success = $committed && !$failedTransition && !$checkReplay;
        if ($browser) {
            self::assertTrue($session->getAuthCompleted());
            self::assertSame(303, $response->code());
            self::assertSame('index.php', $response->headers()->get('Location'));
            self::assertSame('no-store', $response->headers()->get('Cache-Control'));

            return;
        }
        $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($success ? 'OK' : 'ERROR', $body['status']);
        self::assertSame('no-store', $response->headers()->get('Cache-Control'));
        self::assertStringNotContainsString($code, (string)$response->body());
        self::assertStringNotContainsString($code, serialize($_SESSION));
        self::assertSame($committed, $consumed);
        self::assertSame($success, $session->getAuthCompleted());
        if ($success) {
            self::assertNotSame($oldId, session_id());
            self::assertSame('index.php', $body['data']['url']);
            self::assertArrayNotHasKey('recovery', $body['data']);
            self::assertSame($version, $session->getTotpRecoveryProof()?->version);
            self::assertArrayNotHasKey('actions', $body['data']);
        } else {
            self::assertNull($session->getTotpRecoveryProof());
        }
        if ($ambiguousSave) {
            self::assertTrue($handler->reopenFailed);
            $savedSessionId = $handler->failedId;
        }
        if ($checkReplay) {
            self::assertNotNull($savedSessionId);
            self::assertNotSame($oldId, $savedSessionId);
            session_id($savedSessionId);
            $reopened = new Session();
            self::assertSame(403, $this->dispatch('login/recovery', [
                Context::class => $reopened,
                SessionHandlerInterface::class => $handler,
                WebTotpRecoveryRepository::class => $state,
                'webTotpRecoveryEnabled' => true,
            ]));
            self::assertFalse($reopened->getAuthCompleted());
            self::assertNull($reopened->getTotpRecoveryProof());
            self::assertNull($reopened->getVault());
            self::assertNull($container->get(\SP\Domain\Totp\Ports\TotpRecoveryService::class)->recover(7, $code));
        }
    }

    #[WithEnvironmentVariable('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED', '0')]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false, true])]
    public function testPendingResetShowsCodesOnlyAfterConfirmationAndSessionCompletion(
        bool $throwOnSave,
        bool $browser,
        bool $throwOnReopen = false,
    ): void
    {
        $fileHandler = $this->sessionHandlerWithWriteFailure();
        $fileHandler->throwOnReopen = $throwOnReopen;
        $pending = $this->beginPending(PendingLoginStep::Enrollment, $fileHandler);
        $token = $pending->getCSRF();
        Session::close();

        $marker = random_bytes(16);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, false, false));
        $state->method('resetMarker')->willReturn($marker);
        $state->expects(self::once())->method('reserveAttempt')->with(7)->willReturn(true);
        $issued = ['v1-01-0123456789abcdef0123456789abcdef'];
        $confirmed = false;
        $renderedQr = null;
        $state->expects(self::once())->method('confirmReset')
            ->willReturnCallback(static function (TotpEnrollment $enrollment, string $actual) use (
                $marker, $issued, &$confirmed, $browser, &$renderedQr
            ): array {
                self::assertSame(7, $enrollment->userId);
                self::assertTrue($enrollment->active);
                self::assertSame($marker, $actual);
                if ($browser) {
                    $uri = 'otpauth://totp/sysPass:User%207?secret=' . Base32::encodeUpperUnpadded($enrollment->seed)
                        . '&issuer=sysPass&algorithm=SHA1&digits=6&period=30';
                    $expectedQr = (new Writer(new GDLibRenderer(216)))->writeString($uri);
                    self::assertSame(hash('sha256', $expectedQr), $renderedQr);
                }
                $confirmed = true;

                return $issued;
            });
        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())->method('matchingStep')->with(
            self::callback(static fn(string $seed): bool => strlen($seed) === 20),
            '123456',
            self::isInt()
        )->willReturn(intdiv(time(), 30));

        foreach (['start', 'confirm'] as $action) {
            $session = new Session();
            $login = $this->createMock(LoginService::class);
            $login->expects(self::once())->method('doLogin')->willReturnCallback(
                function (?string $from, callable $afterPrimary) use (
                    $session, &$confirmed, $fileHandler, $throwOnSave
                ): LoginResponseDto {
                    return $afterPrimary(
                        7,
                        AuthType::Database,
                        static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                        function () use ($session, &$confirmed, $fileHandler, $throwOnSave): LoginResponseDto {
                            self::assertTrue($confirmed);
                            self::assertFalse($session->getAuthCompleted());
                            $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isLdap' => false]));
                            $fileHandler->throwOnSave = $throwOnSave;

                            return new LoginResponseDto(LoginStatus::OK, 'index.php');
                        },
                    );
                }
            );
            $container = $this->buildContainer(
                self::buildRequest('post', 'index.php', ['r' => 'login/enrollment'],
                    ['action' => $action, 'totpCode' => '123456', 'csrf' => $browser ? $token : ''], [],
                    [
                        'HTTP_X_CSRF' => $browser ? '' : $token,
                        'HTTP_ACCEPT' => $browser ? 'text/html' : 'application/json',
                        'REMOTE_ADDR' => '127.0.0.1',
                        'HTTPS' => 'on',
                    ]),
                [
                    Context::class => $session,
                    SessionHandlerInterface::class => $fileHandler,
                    LoginService::class => $login,
                    WebTotpRecoveryRepository::class => $state,
                    TotpSeedConfirmation::class => $confirmation,
                ],
            );
            ob_start();
            try {
                self::runApp($container);
            } finally {
                ob_end_clean();
                Session::close();
            }
            $response = $container->get(Response::class);
            self::assertSame('no-store', $response->headers()->get('Cache-Control'));
            self::assertStringNotContainsString($issued[0], serialize($_SESSION));
            if ($browser) {
                self::assertStringStartsWith('text/html', $response->headers()->get('Content-Type'));
                if ($action === 'start') {
                    $page = new Crawler((string)$response->body());
                    self::assertCount(0, $page->filterXPath('//body//link[@rel="stylesheet"]'));
                    $hasRecoveryStyles = false;
                    foreach ($page->filterXPath('//head/link[@rel="stylesheet"]')->extract(['href']) as $href) {
                        $query = (string)parse_url($href, PHP_URL_QUERY);
                        parse_str($query, $params);
                        self::assertSame('resource/css', $params['r'] ?? null);
                        $resources = $this->buildContainer(
                            self::buildRequest('get', 'index.php', $params, [], [], [
                                'HTTPS' => 'on',
                                'QUERY_STRING' => $query,
                            ]),
                            [
                                Context::class => new Session(),
                                SessionHandlerInterface::class => $fileHandler,
                                'webTotpRecoveryEnabled' => true,
                            ],
                        );
                        ob_start();
                        try {
                            self::runApp($resources);
                        } finally {
                            $css = (string)ob_get_clean();
                            Session::close();
                        }
                        self::assertSame(200, $resources->get(Response::class)->code());
                        $hasRecoveryStyles = $hasRecoveryStyles || str_contains($css, '.sp-recovery');
                    }
                    self::assertTrue($hasRecoveryStyles);
                    self::assertStringContainsString('name="totpCode"', (string)$response->body());
                    self::assertStringContainsString('alt="Authenticator setup QR code"', (string)$response->body());
                    self::assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo', (string)$response->body());
                    self::assertSame(1, preg_match('~src="data:image/png;base64,([^"]+)"~', (string)$response->body(), $image));
                    $renderedQr = hash('sha256', base64_decode($image[1], true));
                    self::assertStringNotContainsString('<code>', (string)$response->body());
                    self::assertStringNotContainsString('Additional unlock credentials', (string)$response->body());
                    self::assertStringNotContainsString($issued[0], (string)$response->body());
                    self::assertFalse($session->getAuthCompleted());
                } else {
                    self::assertSame(1, substr_count((string)$response->body(), $issued[0]));
                    self::assertTrue($session->getAuthCompleted());
                    self::assertNull($session->getTotpCandidate());
                }
                continue;
            }
            $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
            $saveFailed = $action === 'confirm' && $throwOnSave;
            self::assertSame($saveFailed ? 'ERROR' : 'OK', $body['status']);
            if ($action === 'start') {
                self::assertFalse($session->getAuthCompleted());
                self::assertNull($session->getVault());
                self::assertArrayNotHasKey('codes', $body['data']);
                self::assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/', $body['data']['seed']);
            } elseif ($saveFailed) {
                self::assertTrue($confirmed);
                self::assertStringNotContainsString($issued[0], (string)$response->body());
                self::assertNotNull($fileHandler->failedId);
                if ($throwOnReopen) {
                    self::assertTrue($fileHandler->reopenFailed);
                    $cookie = $response->cookies()->get(session_name());
                    self::assertNotNull($cookie);
                    self::assertSame('', $cookie->getValue());
                    self::assertLessThan(time(), $cookie->getExpire());
                    session_id($fileHandler->failedId);
                    $failedSession = new Session();
                    $failedSession->initialize();
                    self::assertFalse($failedSession->getAuthCompleted());
                    self::assertFalse($failedSession->isLoggedIn());
                    self::assertNull($failedSession->getVault());
                    return;
                }
                session_id($fileHandler->failedId);
                $reopened = new Session();
                $reopened->initialize();
                self::assertFalse($reopened->getAuthCompleted());
                self::assertFalse($reopened->isLoggedIn());
                self::assertNull($reopened->getVault());
            } else {
                self::assertTrue($session->getAuthCompleted());
                self::assertNull($session->getPendingLogin());
                self::assertNull($session->getTotpCandidate());
                self::assertSame($issued, $body['data']['codes']);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testRecoveryManagementClearsProofAndDisclosesCommittedCodesOnce(bool $browser, bool $failAfterCommit = false): void
    {
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        $session = $this->beginPending(PendingLoginStep::Challenge);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            AuthType::Database,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => true]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $now = time();
        $binding = hash('sha256', session_id());
        $proof = new TotpMutationProof(TotpRecoveryVersion::initial(7), $binding, TotpMutationPurpose::Recovery, $now, $now);
        $agent = 'synthetic agent';
        $address = '127.0.0.1';
        $token = bin2hex(random_bytes(32));
        $session->setTotpRecoveryCsrf($browser ? null : $token);
        $session->setTotpRecoveryProof($proof);
        $session->setSessionTimeout(600);
        Session::close();

        $recovery = $this->createMock(TotpRecoveryRepository::class);
        $issued = ['v1-01-0123456789abcdef0123456789abcdef'];
        $handler = $failAfterCommit ? $this->sessionHandlerWithWriteFailure() : null;
        $recovery->expects(self::once())->method('regenerate')->with(7, $binding, $proof)
            ->willReturnCallback(static function () use ($handler, $issued): array {
                if ($handler !== null) {
                    $handler->throwOnSave = true;
                }
                return $issued;
            });
        $state = self::createStub(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, true, false));
        $state->method('hasEnrollment')->willReturn(true);
        $enrollment = self::createStub(TotpEnrollmentRepository::class);
        $enrollment->method('find')->willReturn(new TotpEnrollment(7, true, 'synthetic enrolled seed'));
        $requests = $browser
            ? ['preferences', 'preferences-fallback', 'configuration', 'options', null, true, false]
            : ['options', null, true, false, 'options-after'];
        if ($failAfterCommit) {
            $requests = [true];
        }
        foreach ($requests as $firstRequest) {
            $options = $firstRequest === 'options' || $firstRequest === 'options-after';
            $route = match ($firstRequest) {
                'preferences', 'preferences-fallback' => 'userSettingsManager/index',
                'configuration' => 'configManager/index',
                default => 'login/recovery',
            };
            $personal = $route === 'userSettingsManager/index';
            $params = ['r' => $route];
            if ($personal) {
                $params += ['tab' => $firstRequest === 'preferences' ? 'security' : 'unavailable'];
            }
            $isGet = is_string($firstRequest);
            $container = $this->buildContainer(
                self::buildRequest($isGet ? 'get' : 'post', 'index.php', $params,
                    $isGet ? [] : ['action' => 'regenerate', 'csrf' => $firstRequest === null ? 'invalid' : $token], [],
                    [
                        'HTTP_X_CSRF' => $browser ? '' : str_repeat('f', 64),
                        'HTTP_ACCEPT' => $browser ? 'text/html' : 'application/json',
                        'HTTP_USER_AGENT' => $agent,
                        'REMOTE_ADDR' => $address,
                        'HTTPS' => 'on',
                    ]),
                [
                    Context::class => new Session(),
                    SessionHandlerInterface::class => $handler,
                    TotpRecoveryRepository::class => $recovery,
                    TotpEnrollmentRepository::class => $enrollment,
                    WebTotpRecoveryRepository::class => $state,
                    'webTotpRecoveryEnabled' => true,
                ],
            );
            ob_start();
            try {
                self::runApp($container);
            } finally {
                ob_end_clean();
                Session::close();
            }
            $response = $container->get(Response::class);
            if ($route !== 'login/recovery') {
                $html = (string)$response->body();
                self::assertSame(200, $response->code());
                self::assertSame($personal, str_contains($html, 'name="action" value="regenerate"'));
                self::assertStringNotContainsString('name="action" value="reset-user"', $html);
                if ($personal) {
                    $selected = $firstRequest === 'preferences' ? 'Security' : 'Preferences';
                    self::assertMatchesRegularExpression('/aria-selected="true"\s+tabindex="0">' . $selected . '<\/a>/', $html);
                    $csrfInput = (new Crawler($html))->filterXPath(
                        '//form[.//button[@name="action" and @value="regenerate"]]//input[@name="csrf"]'
                    );
                    self::assertCount(1, $csrfInput);
                    $token = $csrfInput->attr('value');
                    self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token ?? '');
                } else {
                    self::assertStringNotContainsString('verifiedLogin', $html);
                }
                continue;
            }
            if ($options) {
                if ($browser) {
                    self::assertStringNotContainsString('name="action" value="regenerate"', (string)$response->body());
                    self::assertStringNotContainsString('name="action" value="reset-user"', (string)$response->body());
                } else {
                    $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame('OK', $body['status']);
                    self::assertContains('regenerate', $body['data']['actions']);
                    self::assertSame($firstRequest === 'options', $body['data']['usedRecoveryCode']);
                    self::assertArrayNotHasKey('codes', $body['data']);
                }
                continue;
            }
            if ($browser) {
                self::assertSame('no-store', $response->headers()->get('Cache-Control'));
                if ($firstRequest === false) {
                    self::assertSame(303, $response->code());
                    self::assertSame(
                        'index.php?r=userSettingsManager/index&tab=security&recovery=retry',
                        $response->headers()->get('Location'),
                    );
                    self::assertStringNotContainsString($issued[0], (string)$response->body());
                    continue;
                }
                self::assertStringStartsWith('text/html', $response->headers()->get('Content-Type'));
                self::assertSame($firstRequest === true ? 1 : 0, substr_count((string)$response->body(), $issued[0]));
                continue;
            }
            $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('no-store', $response->headers()->get('Cache-Control'));
            self::assertSame('no-referrer', $response->headers()->get('Referrer-Policy'));
            if ($failAfterCommit) {
                self::assertNotNull($handler->failedId);
                self::assertSame('ERROR', $body['status']);
                self::assertTrue($body['data']['regenerationUnconfirmed'] ?? false);
                self::assertArrayNotHasKey('codes', $body['data']);
                continue;
            }
            self::assertSame($firstRequest ? 'OK' : 'ERROR', $body['status']);
            self::assertSame($firstRequest ? $issued : null, $body['data']['codes'] ?? null);
            if ($firstRequest === false) {
                self::assertTrue($body['data']['regenerateCredentialsRequired']);
            }
        }
    }

    public function testRecoveryRejectsACsrfTokenFromAnotherSessionWithTheSameClientFingerprint(): void
    {
        $reset = $this->createMock(TotpAdministratorReset::class);
        $reset->expects(self::never())->method('resetByAdministrator');

        $tokens = [];
        for ($index = 0; $index < 2; $index++) {
            session_id('');
            $this->startRecoveryAdministratorSession();
            $result = $this->requestRecovery('get', [], $reset);
            self::assertSame('OK', $result['status']);
            $tokens[] = $result['data']['csrf'];
        }

        $result = $this->requestRecovery('post', [
            'action' => 'reset-user',
            'csrf' => $tokens[0],
            'targetId' => '8',
            'verifiedLogin' => 'verified-user',
            'confirmReset' => 'yes',
        ], $reset);
        self::assertSame('ERROR', $result['status']);
        self::assertNotSame($tokens[0], $tokens[1]);
    }

    public function testRecoveryRejectsTheOldCsrfTokenAfterSessionRotation(): void
    {
        $reset = $this->createMock(TotpAdministratorReset::class);
        $reset->expects(self::once())->method('resetByAdministrator')
            ->with(7, 8, 'verified-user', '127.0.0.1', null)->willReturn(true);
        $this->startRecoveryAdministratorSession();
        $before = $this->requestRecovery('get', [], $reset);
        self::assertSame('OK', $before['status']);
        $oldId = session_id();

        $session = new Session();
        $session->initialize();
        $session->setSidStartTime(time() - 180);
        CryptSession::saveSessionKey('synthetic master key', $session);
        Session::close();

        $after = $this->requestRecovery('get', [], $reset);
        self::assertSame('OK', $after['status']);
        self::assertNotSame($oldId, session_id());
        self::assertNotSame($before['data']['csrf'], $after['data']['csrf']);

        $resetForm = ['action' => 'reset-user', 'targetId' => '8', 'verifiedLogin' => 'verified-user', 'confirmReset' => 'yes'];
        self::assertSame('ERROR', $this->requestRecovery('post', $resetForm + ['csrf' => $before['data']['csrf']], $reset)['status']);
        self::assertSame('OK', $this->requestRecovery('post', $resetForm + ['csrf' => $after['data']['csrf']], $reset)['status']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, 'set'])]
    #[TestWith([true, 'enrollment'])]
    public function testExpiredRegenerationProofRequiresInlineVerification(bool $mandatory, string $stale = ''): void
    {
        $this->startRecoveryAdministratorSession();
        $session = new Session();
        $session->initialize();
        $binding = hash('sha256', session_id());
        $previousVersion = TotpRecoveryVersion::initial(7);
        $version = match ($stale) {
            'set' => $previousVersion->nextSet(),
            'enrollment' => TotpRecoveryVersion::initial(7),
            default => $previousVersion,
        };
        $verifiedAt = $stale === '' ? time() - 301 : time();
        $session->setTotpRecoveryProof(new TotpMutationProof(
            $previousVersion, $binding, TotpMutationPurpose::Recovery, $verifiedAt, $verifiedAt,
        ));
        Session::close();

        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn($mandatory);
        $password = $this->createMock(CurrentPasswordVerification::class);
        $password->expects(self::exactly(3))->method('verify')->with(7)->willReturnCallback(
            static fn(int $id, string $value): ?string => $value === 'synthetic password' ? 'verifier' : null,
        );
        $recovery = $this->createMock(TotpRecoveryService::class);
        $recovery->method('hasEnrollment')->willReturn(true);
        $recovery->method('hasActiveEnrollment')->willReturn(true);
        $recovery->expects(self::exactly(2))->method('verifyAuthenticator')->with(7)->willReturnCallback(
            static fn(int $id, string $code): ?TotpRecoveryVersion => $code === '123456' ? $version : null,
        );
        $commits = 0;
        $recovery->expects(self::exactly($stale === '' ? 1 : 2))->method('regenerate')->willReturnCallback(
            static function (int $id, string $binding, TotpMutationProof $proof) use (&$commits, $version): ?array {
                self::assertTrue($proof->permits($id, $binding, TotpMutationPurpose::Regenerate, time()));
                if ($proof->version != $version) {
                    return null;
                }
                ++$commits;

                return ['synthetic-new-code'];
            },
        );
        $dependencies = [
            TotpPolicyRepository::class => $policy,
            TotpRecoveryService::class => $recovery,
            CurrentPasswordVerification::class => $password,
        ];
        $reset = self::createStub(TotpAdministratorReset::class);
        $options = $this->requestRecovery('get', [], $reset, $dependencies);
        if ($stale === '') {
            $session = new Session();
            $session->initialize();
            $session->setSidStartTime(time() - 180);
            CryptSession::saveSessionKey('synthetic master key', $session);
            Session::close();
        }
        $post = ['action' => 'regenerate', 'csrf' => $options['data']['regenerateCsrf']];
        self::assertSame('ERROR', $this->requestRecovery('post', ['action' => 'regenerate'], $reset, $dependencies)['status']);
        $prompt = $this->requestRecovery('post', $post, $reset, $dependencies);
        self::assertTrue($prompt['data']['regenerateCredentialsRequired'] ?? false, $prompt['description'] ?? '');
        self::assertTrue($this->requestRecovery('get', [], $reset, $dependencies)['data']['usedRecoveryCode']);
        self::assertSame(0, $commits);
        self::assertContains('regenerate', $options['data']['actions']);

        $credentials = [
            'regeneratePassword' => 'synthetic password',
            'totpCode' => '123456',
        ];
        $session = new Session();
        $session->initialize();
        $confirmation = $session->getTotpRegenerateConfirmation();
        self::assertNotNull($confirmation);
        $session->setTotpRegenerateConfirmation(new TotpDisableConfirmation(
            $confirmation->ticket, $confirmation->scope, time() - 1,
        ));
        Session::close();
        $expired = $this->requestRecovery('post', $post + $credentials + [
            'regenerateTicket' => $prompt['data']['regenerateTicket'],
        ], $reset, $dependencies);
        self::assertNotSame($prompt['data']['regenerateTicket'], $expired['data']['regenerateTicket']);
        $session = new Session();
        $session->initialize();
        $wrongAction = bin2hex(random_bytes(32));
        $session->setTotpDisableConfirmation(new TotpDisableConfirmation(
            $wrongAction, hash('sha256', serialize([7, 7, null])), time() + 300,
        ));
        Session::close();
        $wrong = $this->requestRecovery('post', $post + $credentials + [
            'regenerateTicket' => $wrongAction,
        ], $reset, $dependencies);
        self::assertNotSame($wrongAction, $wrong['data']['regenerateTicket']);
        $post['regenerateTicket'] = $wrong['data']['regenerateTicket'];
        foreach (['regeneratePassword' => 'wrong password', 'totpCode' => '654321'] as $field => $rejected) {
            $retry = $this->requestRecovery('post', $post + [$field => $rejected] + $credentials, $reset, $dependencies);
            self::assertSame($post['regenerateTicket'], $retry['data']['regenerateTicket']);
            self::assertSame(0, $commits);
        }
        $issued = $this->requestRecovery('post', $post + $credentials, $reset, $dependencies);
        self::assertSame(['synthetic-new-code'], $issued['data']['codes']);
        self::assertSame(1, $commits);
        self::assertFalse($this->requestRecovery('get', [], $reset, $dependencies)['data']['usedRecoveryCode']);
        $session = new Session();
        $session->initialize();
        self::assertTrue($session->isLoggedIn());
        self::assertTrue($session->getAuthCompleted());
        Session::close();
        $replay = $this->requestRecovery('post', $post + $credentials, $reset, $dependencies);
        self::assertArrayNotHasKey('codes', $replay['data']);
        $session = new Session();
        $session->initialize();
        $session->setLastActivity(time() - 601);
        Session::close();
        $expiredSession = $this->recoveryResponse('post', $post + $credentials, $reset, $dependencies, ajax: true);
        $expiredBody = json_decode((string)$expiredSession->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(10, $expiredBody['status']);
        self::assertStringNotContainsString('regenerateTicket', (string)$expiredSession->body());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMandatoryInactiveEnrollmentCanRegenerateWithValidProof(bool $html): void
    {
        $this->startRecoveryAdministratorSession();
        $session = new Session();
        $session->initialize();
        $now = time();
        $proof = new TotpMutationProof(
            TotpRecoveryVersion::initial(7), hash('sha256', session_id()), TotpMutationPurpose::Recovery, $now, $now,
        );
        $session->setTotpRecoveryProof($proof);
        Session::close();

        $policy = self::createConfiguredStub(TotpPolicyRepository::class, ['isMandatory' => true]);
        $recovery = $this->createMock(TotpRecoveryService::class);
        $recovery->method('hasEnrollment')->willReturn(true);
        $recovery->method('hasActiveEnrollment')->willReturn(false);
        $recovery->expects(self::once())->method('regenerate')->with(7, hash('sha256', session_id()), $proof)
            ->willReturn(['synthetic-new-code']);
        $recovery->expects(self::never())->method('verifyAuthenticator');
        $dependencies = [TotpPolicyRepository::class => $policy, TotpRecoveryService::class => $recovery];
        $reset = self::createStub(TotpAdministratorReset::class);
        $options = $this->requestRecovery('get', [], $reset, $dependencies);
        self::assertContains('regenerate', $options['data']['actions']);
        $post = ['action' => 'regenerate', 'csrf' => $options['data']['regenerateCsrf']];
        $response = $this->recoveryResponse('post', $post, $reset, $dependencies, html: $html);
        $body = (string)$response->body();
        if ($html) {
            $page = new Crawler($body);
            self::assertSame('synthetic-new-code', $page->filterXPath('//main//ul/li/code')->text());
            self::assertStringNotContainsString('Your authenticator is now enabled.', $page->filterXPath('//main')->text());
            self::assertCount(0, $page->filterXPath('//script | //*[@data-totp-copy-codes]'));
            self::assertSame("script-src 'none'", $response->headers()->get('Content-Security-Policy'));
            self::assertSame('no-store', $response->headers()->get('Cache-Control'));
        } else {
            $issued = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['synthetic-new-code'], $issued['data']['codes']);
        }
        $retry = $this->requestRecovery('post', $post, $reset, $dependencies);
        self::assertSame('ERROR', $retry['status']);
        self::assertArrayNotHasKey('regenerateTicket', $retry['data'] ?? []);
    }

    public function testRecoveryProofSurvivesHttpRotationOnlyUntilItsOriginalExpiry(): void
    {
        $this->startRecoveryAdministratorSession();
        $reset = self::createStub(TotpAdministratorReset::class);
        $version = TotpRecoveryVersion::initial(7);
        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturnCallback(
            static fn(string $seed, string $code, int $now): ?int => $code === '123456' ? intdiv($now, 30) : null
        );
        $sets = self::createStub(TotpRecoveryRepository::class);
        $sets->method('currentVersion')->willReturn($version);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, true, false));
        $state->method('hasEnrollment')->willReturn(true);
        $state->method('reserveAttempt')->willReturn(true);
        $seed = null;
        $state->expects(self::once())->method('replaceAndIssue')->willReturnCallback(
            static function (int $id, string $binding, TotpMutationProof $proof, TotpEnrollment $candidate) use (&$seed): array {
                self::assertSame(7, $id);
                self::assertSame(hash('sha256', session_id()), $binding);
                self::assertSame($seed, Base32::encodeUpperUnpadded($candidate->seed));
                return ['synthetic-replacement-code'];
            }
        );
        $dependencies = [
            WebTotpRecoveryRepository::class => $state,
            TotpSeedConfirmation::class => $confirmation,
            TotpRecoveryRepository::class => $sets,
            TotpEnrollmentRepository::class => self::createConfiguredStub(TotpEnrollmentRepository::class, [
                'find' => new TotpEnrollment(7, true, 'synthetic enrolled seed'),
            ]),
        ];

        foreach ([180, 301] as $age) {
            $session = new Session();
            $session->initialize();
            $oldId = session_id();
            $token = bin2hex(random_bytes(32));
            $session->setTotpRecoveryCsrf($token);
            $session->setTotpRecoveryProof(new TotpMutationProof(
                $version, hash('sha256', $oldId), TotpMutationPurpose::Recovery, time() - $age, time() - $age,
            ));
            Session::close();
            if ($age === 180) {
                $start = $this->requestRecovery('post', ['action' => 'start', 'csrf' => $token], $reset, $dependencies);
                self::assertSame('OK', $start['status']);
                $seed = $start['data']['seed'];
            }
            $session = new Session();
            $session->initialize();
            $session->setSidStartTime(time() - 180);
            CryptSession::saveSessionKey('synthetic master key', $session);
            Session::close();

            $result = $this->requestRecovery('get', [], $reset, $dependencies);
            self::assertNotSame($oldId, session_id());
            self::assertSame('OK', $result['status']);
            self::assertTrue($result['data']['usedRecoveryCode']);
            if ($age === 180) {
                self::assertContains('regenerate', $result['data']['actions']);
                self::assertContains('confirm', $result['data']['actions']);
                self::assertSame($token, $result['data']['csrf']);
                $retry = $this->recoveryResponse('post', [
                    'action' => 'confirm', 'csrf' => $token, 'totpCode' => 'synthetic-invalid',
                ], $reset, $dependencies, html: true);
                $retryBody = (string)$retry->body();
                self::assertSame("script-src 'none'", $retry->headers()->get('Content-Security-Policy'));
                self::assertSame('no-store', $retry->headers()->get('Cache-Control'));
                self::assertStringContainsString('Enter a new code and try again', $retryBody);
                self::assertStringContainsString('name="totpCode"', $retryBody);
                self::assertStringNotContainsString('synthetic-invalid', $retryBody);
                self::assertStringNotContainsString('<script', $retryBody);

                $inline = $this->recoveryResponse('post', [
                    'action' => 'start', 'csrf' => $token, 'inlineReplacement' => '1',
                ], $reset, $dependencies);
                $inlineData = json_decode((string)$inline->body(), true, flags: JSON_THROW_ON_ERROR)['data'];
                self::assertSame('no-store', $inline->headers()->get('Cache-Control'));
                self::assertSame('no-referrer', $inline->headers()->get('Referrer-Policy'));
                self::assertArrayNotHasKey('seed', $inlineData);
                self::assertStringStartsWith("\x89PNG", base64_decode($inlineData['qr'], true));
                $candidate = $inlineData['replacementCandidate'];
                $retry = $this->requestRecovery('post', [
                    'action' => 'confirm', 'csrf' => $token, 'totpCode' => 'synthetic-invalid',
                    'inlineReplacement' => '1', 'replacementCandidate' => $candidate,
                ], $reset, $dependencies);
                self::assertSame('ERROR', $retry['status']);
                self::assertSame(['retryConfirmation' => true], $retry['data']);
                $stale = $this->requestRecovery('post', [
                    'action' => 'confirm', 'csrf' => $token, 'totpCode' => '123456',
                    'inlineReplacement' => '1', 'replacementCandidate' => str_repeat('0', 64),
                ], $reset, $dependencies);
                self::assertSame('ERROR', $stale['status']);
                self::assertSame(['restartReplacement' => true], $stale['data']);

                // Start through the legacy JSON contract again to verify its confirmation remains compatible.
                $start = $this->requestRecovery('post', ['action' => 'start', 'csrf' => $token], $reset, $dependencies);
                $seed = $start['data']['seed'];
                $confirmed = $this->requestRecovery('post', [
                    'action' => 'confirm', 'csrf' => $token, 'totpCode' => '123456',
                ], $reset, $dependencies);
                self::assertSame('OK', $confirmed['status']);
                self::assertSame(['synthetic-replacement-code'], $confirmed['data']['codes']);
                self::assertFalse($this->requestRecovery('get', [], $reset, $dependencies)['data']['usedRecoveryCode']);
            } else {
                self::assertNotContains('start', $result['data']['actions']);
                self::assertContains('regenerate', $result['data']['actions']);
                self::assertNotContains('confirm', $result['data']['actions']);
                self::assertNotSame($token, $result['data']['csrf']);
                $expired = $this->requestRecovery('post', [
                    'action' => 'regenerate', 'csrf' => $result['data']['csrf'],
                ], $reset, $dependencies);
                self::assertSame('ERROR', $expired['status']);
                self::assertTrue($expired['data']['regenerateCredentialsRequired']);
                $expiredReplacement = $this->requestRecovery('post', [
                    'action' => 'confirm', 'csrf' => $result['data']['csrf'], 'totpCode' => '123456',
                    'inlineReplacement' => '1', 'replacementCandidate' => str_repeat('0', 64),
                ], $reset, $dependencies);
                self::assertSame('ERROR', $expiredReplacement['status']);
                self::assertSame(['retrySecurity' => true], $expiredReplacement['data']);
            }

            $shell = $this->dispatchResponse('index', $dependencies + ['webTotpRecoveryEnabled' => true]);
            self::assertSame(200, $shell->code());
            self::assertSame($age === 301, str_contains((string)$shell->body(), 'data-totp-recovery-notice'));
            if ($age === 301) {
                $session = new Session();
                $session->initialize();
                self::assertNull($session->getTotpRecoveryProof());
                self::assertTrue($session->hasTotpRecoveryNotice());
                $session->clearAuthentication();
                self::assertFalse($session->hasTotpRecoveryNotice());
                Session::close();
            }
        }
    }

    #[TestWith(['none'])]
    #[TestWith(['account-disabled'])]
    #[TestWith(['grant-replaced'])]
    #[TestWith(['directory-revoked'])]
    public function testLdapEnrollmentHandoffDefersWrapperAndRevalidatesAuthorization(string $failure): void
    {
        $denied = $failure !== 'none';
        $user = new UserModel(['id' => 7, 'login' => 'synthetic-user', 'isLdap' => true, 'lastUpdateMPass' => 0]);
        $lockHeld = false;
        $lock = $this->createMock(MasterPasswordRequestLock::class);
        $lock->expects(self::exactly(3))->method('acquire')->willReturnCallback(static function () use (&$lockHeld): void {
            self::assertFalse($lockHeld);
            $lockHeld = true;
        });
        $lock->expects(self::exactly(3))->method('release')->willReturnCallback(static function () use (&$lockHeld): void {
            self::assertTrue($lockHeld);
            $lockHeld = false;
        });
        $users = self::createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static function () use (&$user, &$lockHeld): UserModel {
            self::assertTrue($lockHeld);

            return $user;
        });
        $configData = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLdapEnabled' => true,
        ]));
        $config = self::createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($configData);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, false, false));
        $state->method('resetMarker')->willReturn(random_bytes(16));
        $state->method('reserveAttempt')->willReturn(true);
        $state->expects($denied ? self::never() : self::once())->method('confirmReset')->willReturnCallback(
            static function (TotpEnrollment $entry, string $marker, int $primary, int $seedAt, int $step, callable $commit): array {
                $commit();
                return ['synthetic-code'];
            }
        );
        $directory = $this->createMock(LdapAuthService::class);
        $directory->expects(in_array($failure, ['none', 'directory-revoked'], true) ? self::once() : self::never())
            ->method('isEligible')->with('submitted-alias', 'uid=original,dc=example,dc=test', '597ae2f6-16a6-1027-98f4-d28b5365dc14')
            ->willReturn($failure !== 'directory-revoked');
        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturn(intdiv(time(), 30));
        $wrappers = $this->createMock(UserMasterPassService::class);
        $wrappers->expects($denied ? self::never() : self::once())->method('persistPreparedWrapper')
            ->with(self::isInstanceOf(UserDto::class), 'encrypted-wrapper', 'protected-wrapper-key')
            ->willReturnCallback(static function () use (&$user, &$lockHeld): void {
                self::assertTrue($lockHeld);
                $user = $user->mutate(['lastUpdateMPass' => 1_700_000_000]);
            });
        $grant = 'synthetic-temporary-grant';
        $temporaryMasterPass = self::createStub(TemporaryMasterPassService::class);
        $temporaryMasterPass->method('activeGrant')->willReturnCallback(static function () use (&$grant): string {
            return $grant;
        });

        $csrf = null;
        foreach (['login', 'start', 'confirm'] as $action) {
            $session = new Session();
            $login = $this->createMock(LoginService::class);
            if ($action === 'login') {
                $login->expects(self::once())->method('doLogin')->willReturnCallback(
                    static fn(?string $from, callable $afterPrimary): LoginResponseDto => $afterPrimary(
                        7,
                        AuthType::Ldap,
                        static function (callable $defer) use ($session): void {
                            $defer(static fn() => self::fail('Persisted the wrapper at primary sign-in'), [
                                'pass' => 'encrypted-wrapper', 'key' => 'protected-wrapper-key',
                            ], 'synthetic-temporary-grant');
                            CryptSession::saveSessionKey('synthetic master key', $session);
                        },
                        static fn() => self::fail('Established a full session at primary sign-in'),
                        UserDto::fromModel($user),
                        ['login' => 'submitted-alias', 'dn' => 'uid=original,dc=example,dc=test',
                            'directoryId' => '597ae2f6-16a6-1027-98f4-d28b5365dc14'],
                    )
                );
            } else {
                $login->expects(self::never())->method('doLogin');
            }
            if ($action === 'confirm') {
                if ($failure === 'account-disabled') {
                    $user = $user->mutate(['isDisabled' => true]);
                } elseif ($failure === 'grant-replaced') {
                    $grant = 'synthetic-new-grant';
                }
                if (!$denied) {
                    $login->expects(self::once())->method('establishUserSession')->willReturnCallback(
                        static function (UserDto $verified) use ($session): LoginResponseDto {
                            $session->setUserData($verified);
                            return new LoginResponseDto(LoginStatus::OK, 'index.php');
                        }
                    );
                }
            }
            $container = $this->buildContainer(self::buildRequest(
                'post', 'index.php', ['r' => $action === 'login' ? 'login/login' : 'login/enrollment'],
                ['action' => $action, 'csrf' => $csrf, 'totpCode' => '123456'], [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ), [
                Context::class => $session,
                SessionHandlerInterface::class => null,
                LoginService::class => $login,
                UserService::class => $users,
                UserMasterPassService::class => $wrappers,
                MasterPasswordRequestLock::class => $lock,
                LdapAuthService::class => $directory,
                TemporaryMasterPassService::class => $temporaryMasterPass,
                ConfigFileService::class => $config,
                WebTotpRecoveryRepository::class => $state,
                TotpSeedConfirmation::class => $confirmation,
                'webTotpRecoveryEnabled' => true,
                'sessionTotpHandoff' => \DI\autowire(LocalTotpChallenge::class)->constructorParameter('store', null)
                    ->constructorParameter('cookieWriter', new \DI\Definition\ValueDefinition(static function (string $name, string $value): bool {
                        $_COOKIE[$name] = $value;
                        return true;
                    })),
            ]);
            ob_start();
            try {
                self::runApp($container);
            } finally {
                ob_end_clean();
                Session::close();
            }
            $body = json_decode((string)$container->get(Response::class)->body(), true, flags: JSON_THROW_ON_ERROR);
            $expected = $action === 'confirm' && $denied ? 'ERROR' : 'OK';
            self::assertSame($expected, $body['status'], $action . ' ' . ($body['description'] ?? ''));
            if ($action === 'login') {
                $csrf = $session->getCSRF();
                self::assertNotNull($csrf);
                self::assertNotNull($session->getPendingKeyEnvelope());
                self::assertStringNotContainsString('synthetic master key', serialize($_SESSION));
            }
            self::assertSame($action === 'confirm' && !$denied, $session->getAuthCompleted());
            if ($action === 'confirm' && !$denied) {
                self::assertSame(1_700_000_000, $session->getUserData()->lastUpdateMPass);
            }
        }
    }

    #[TestWith(['disable', 'fresh', true, true, true, true])]
    #[TestWith(['disable-user', 'fresh', true, true, true, true])]
    #[TestWith(['disable', 'missing', true, true, true, false])]
    #[TestWith(['disable', 'expired', true, true, true, false])]
    #[TestWith(['disable-user', 'missing', true, true, true, false])]
    #[TestWith(['disable-user', 'expired', true, true, true, false])]
    #[TestWith(['disable', 'recovery', true, true, true, false])]
    #[TestWith(['disable', 'fresh', false, true, true, false])]
    #[TestWith(['disable-user', 'fresh', true, false, true, false])]
    #[TestWith(['disable-user', 'fresh', true, true, false, false])]
    #[TestWith(['disable-user', 'fresh', true, true, true, false, false])]
    #[TestWith(['disable', 'fresh', true, true, true, true, false])]
    #[TestWith(['disable-user', 'fresh', true, true, true, false, true, '7'])]
    public function testDisableRequiresHttpsCsrfConfirmationAndFreshProof(
        string $action, string $evidence, bool $https, bool $csrf, bool $confirmed, bool $allowed,
        bool $administrator = true,
        string $suppliedTargetId = '8',
    ): void {
        $this->startRecoveryAdministratorSession($administrator);
        $session = new Session();
        $session->initialize();
        $token = bin2hex(random_bytes(32));
        $session->setTotpRecoveryCsrf($token);
        $now = time();
        if ($evidence !== 'missing') {
            $session->setTotpRecoveryProof(new TotpMutationProof(
                TotpRecoveryVersion::initial(7),
                hash('sha256', session_id()),
                $evidence === 'recovery' ? TotpMutationPurpose::Recovery : TotpMutationPurpose::PasswordAndAuthenticator,
                $evidence === 'expired' ? $now - 301 : $now,
                $now,
                TotpMutationProof::credentialRevision('synthetic verifier'),
            ));
        }
        Session::close();
        $disable = $this->createMock(TotpEnrollmentDisable::class);
        $disable->expects($allowed ? self::once() : self::never())->method('disable')->with(self::callback(
            static fn(DisableTotpCommand $command): bool => $command->actorId === 7
                && $command->targetId === ($action === 'disable' ? 7 : 8)
                && $command->verifiedLogin === ($action === 'disable' ? null : 'verified-user')
        ))->willReturn(true);
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'login/recovery'], [
                'action' => $action,
                'csrf' => $csrf ? $token : 'invalid',
                'targetId' => $suppliedTargetId,
                'verifiedLogin' => 'verified-user',
                'confirmDisable' => $confirmed ? 'yes' : '',
            ], [], [
                'HTTP_USER_AGENT' => 'synthetic agent',
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTPS' => $https ? 'on' : 'off',
            ]),
            [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
                WebTotpRecoveryRepository::class => self::createConfiguredStub(WebTotpRecoveryRepository::class, [
                    'enabledSessionState' => new WebSessionState(null, $administrator, false),
                ]),
                TotpEnrollmentDisable::class => $disable,
                'webTotpRecoveryEnabled' => true,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $body = json_decode((string)$container->get(Response::class)->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($allowed ? 'OK' : 'ERROR', $body['status']);
        self::assertSame($allowed ? true : null, $body['data']['authenticatorDisabled'] ?? null);
        if ($https && $csrf && $confirmed && $administrator && in_array($evidence, ['missing', 'expired', 'recovery'], true)) {
            self::assertTrue($body['data']['disableCredentialsRequired'] ?? false);
        }
        if ($allowed && $action === 'disable') {
            self::assertSame('index.php?r=login/index', $body['data']['url']);
        }
    }

    #[TestWith(['disable', AuthType::Database, false])]
    #[TestWith(['disable', AuthType::Ldap, false])]
    #[TestWith(['disable-user', AuthType::Browser, false])]
    #[TestWith(['disable-user', AuthType::Database, true])]
    #[TestWith(['disable', AuthType::Database, false, 'ldap-disabled'])]
    #[TestWith(['disable-user', AuthType::Database, false, 'ldap-fallback'])]
    #[TestWith(['disable', AuthType::Database, false, 'invalidated-proof'])]
    #[TestWith(['disable-user', AuthType::Database, false, 'invalidated-proof'])]
    public function testInlineDisableVerifiesCurrentActorAndKeepsTheConfirmedTarget(
        string $action, AuthType $provider, bool $stale, string $scenario = '',
    ): void {
        $admin = $action === 'disable-user';
        $this->startRecoveryAdministratorSession($admin, $provider);
        $session = new Session();
        $session->initialize();
        $csrf = $session->initializeTotpDisableCsrf();
        $invalidatedProof = $scenario === 'invalidated-proof';
        $verifiedAt = $invalidatedProof ? time() : time() - 301;
        $session->setTotpRecoveryProof(new TotpMutationProof(
            TotpRecoveryVersion::initial(7),
            hash('sha256', session_id()),
            TotpMutationPurpose::PasswordAndAuthenticator,
            $verifiedAt, $verifiedAt,
            TotpMutationProof::credentialRevision('expired verifier'),
        ));
        Session::close();

        $password = ' synthetic password &<> ';
        $validCode = '038291';
        $hash = Hash::hashKey($password);
        $user = new UserModel([
            'id' => 7, 'login' => 'acting-user', 'pass' => $hash,
            'isLdap' => $provider === AuthType::Ldap || in_array($scenario, ['ldap-disabled', 'ldap-fallback'], true),
        ]);
        $isLdap = $provider === AuthType::Ldap;
        $users = $this->createMock(UserService::class);
        $users->expects(self::exactly($isLdap ? 4 : 3))->method('getById')->with(7)->willReturn($user);
        $track = $this->createMock(TrackService::class);
        $track->method('buildTrackRequest')->willReturn(new TrackRequest(time(), 'login', '127.0.0.1'));
        $limited = false;
        $track->method('checkTracking')->with(self::isInstanceOf(TrackRequest::class), false)
            ->willReturnCallback(static function () use (&$limited): bool {
                return $limited;
            });
        $track->expects(self::exactly($isLdap ? 2 : 1))->method('add')->willReturn(1);
        $recovery = $this->createMock(TotpRecoveryService::class);
        $recovery->expects(self::exactly(2))->method('verifyAuthenticator')
            ->willReturnCallback(static function (int $id, string $code) use ($validCode): ?TotpRecoveryVersion {
                self::assertSame(7, $id);

                return $code === $validCode ? TotpRecoveryVersion::initial(7) : null;
            });
        $directory = null;
        if ($isLdap) {
            $directory = $this->createMock(LdapAuthService::class);
            $directoryCalls = 0;
            $directory->expects(self::exactly(3))->method('authenticate')->willReturnCallback(
                static function ($credentials) use ($password, &$directoryCalls): LdapAuthData {
                    self::assertSame('acting-user', $credentials->getLoginUser());
                    self::assertSame($password, $credentials->getLoginPass());

                    // A matching local verifier cannot substitute for a rejected directory bind.
                    return ++$directoryCalls === 1 ? (new LdapAuthData(true))->fail() : (new LdapAuthData(true))->success();
                },
            );
        } elseif ($scenario === 'ldap-fallback') {
            $directory = $this->createMock(LdapAuthService::class);
            $directory->expects(self::exactly(2))->method('authenticate')->willReturn((new LdapAuthData(false))->fail());
        }
        $disable = $this->createMock(TotpEnrollmentDisable::class);
        $disable->expects(self::exactly($invalidatedProof ? 2 : 1))->method('disable')->with(self::callback(
            static fn(DisableTotpCommand $command): bool => $command->actorId === 7
                && $command->targetId === ($admin ? 8 : 7)
                && $command->verifiedLogin === ($admin ? 'verified-user' : null)
                && ($command->proof->matchesCredential($hash)
                    || ($invalidatedProof && $command->proof->matchesCredential('expired verifier')))
                && $command->proof->permits(7, $command->sessionBinding, TotpMutationPurpose::Disable, time())
        ))->willReturnCallback(static function (DisableTotpCommand $command) use ($hash, $stale): bool {
            if (!$command->proof->matchesCredential($hash)) {
                throw TotpDisableException::actorProofInvalid();
            }

            return !$stale;
        });
        $post = [
            'action' => $action, 'csrf' => $csrf, 'confirmDisable' => 'yes',
            'targetId' => '8', 'verifiedLogin' => 'verified-user',
        ];
        $context = null;
        $request = function (array $fields) use ($users, $track, $recovery, $directory, $disable, $post, $admin, &$context): array {
            $context = new Session();
            $container = $this->buildContainer(
                self::buildRequest('post', 'index.php', ['r' => 'login/recovery'], $fields + $post, [], [
                    'HTTP_USER_AGENT' => 'synthetic agent', 'REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on',
                ]),
                [
                    Context::class => $context,
                    SessionHandlerInterface::class => null,
                    UserService::class => $users,
                    TrackService::class => $track,
                    TotpRecoveryService::class => $recovery,
                    WebTotpRecoveryRepository::class => self::createConfiguredStub(WebTotpRecoveryRepository::class, [
                        'enabledSessionState' => new WebSessionState(null, $admin, false),
                    ]),
                    TotpEnrollmentDisable::class => $disable,
                    'currentPasswordLdap' => $directory,
                    'webTotpRecoveryEnabled' => true,
                ],
            );
            ob_start();
            try {
                self::runApp($container);
                $body = (string)$container->get(Response::class)->body();
            } finally {
                ob_end_clean();
                Session::close();
            }

            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        };
        $prompt = $request([]);
        self::assertTrue($prompt['data']['disableCredentialsRequired'] ?? false);
        if ($invalidatedProof) {
            self::assertNull($context->getTotpRecoveryProof());
        }
        $credentials = [
            'disableTicket' => $prompt['data']['disableTicket'], 'disablePassword' => $password, 'totpCode' => $validCode,
        ];
        self::assertSame('ERROR', $request(['confirmDisable' => ''] + $credentials)['status']);
        if ($admin) {
            self::assertSame('ERROR', $request(['verifiedLogin' => 'different-user'] + $credentials)['status']);
        }
        $session = new Session();
        $session->initialize();
        $confirmation = $session->getTotpDisableConfirmation();
        self::assertNotNull($confirmation);
        $session->setTotpDisableConfirmation(new TotpDisableConfirmation(
            $confirmation->ticket,
            $confirmation->scope,
            time(),
        ));
        Session::close();
        self::assertSame('ERROR', $request($credentials)['status']);
        $credentials['disableTicket'] = $request([])['data']['disableTicket'];

        $oldId = session_id();
        $session = new Session();
        $session->initialize();
        $session->setSidStartTime(time() - 180);
        CryptSession::saveSessionKey('synthetic master key', $session);
        Session::close();
        if ($isLdap) {
            $rejected = $request($credentials);
            self::assertSame('ERROR', $rejected['status']);
            self::assertTrue($rejected['data']['disableCredentialsRequired'] ?? false);
        }
        foreach (['disablePassword' => 'wrong password', 'totpCode' => '292894'] as $field => $invalid) {
            $rejected = $request([$field => $invalid] + $credentials);
            self::assertSame('ERROR', $rejected['status']);
            self::assertTrue($rejected['data']['disableCredentialsRequired'] ?? false, $field . ' ' . $rejected['description']);
            self::assertStringContainsString('Verification failed', $rejected['description']);
        }
        self::assertNotSame($oldId, session_id());
        $limited = true;
        $rejected = $request($credentials);
        self::assertSame('ERROR', $rejected['status']);
        self::assertTrue($rejected['data']['disableCredentialsRequired'] ?? false);
        $limited = false;
        $result = $request($credentials);
        self::assertSame($stale ? 'ERROR' : 'OK', $result['status']);
        self::assertSame(!$admin && !$stale ? 'index.php?r=login/index' : null, $result['data']['url'] ?? null);
        self::assertSame($admin, $context->getAuthCompleted());
        if ($admin) {
            self::assertSame('ERROR', $request($credentials)['status']);
        }
        self::assertStringNotContainsString($password, serialize($_SESSION));
        self::assertStringNotContainsString($validCode, serialize($_SESSION));
    }

    private function startRecoveryAdministratorSession(bool $administrator = true, AuthType $provider = AuthType::Database): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge, provider: $provider);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            $provider,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session, $administrator): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => $administrator]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $session->setSessionTimeout(600);
        Session::close();
    }

    private function requestRecovery(string $method, array $post, TotpAdministratorReset $reset, array $dependencies = []): array
    {
        return json_decode(
            (string)$this->recoveryResponse($method, $post, $reset, $dependencies)->body(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function recoveryResponse(
        string $method,
        array $post,
        TotpAdministratorReset $reset,
        array $dependencies,
        bool $html = false,
        bool $ajax = false,
    ): Response
    {
        $container = $this->buildContainer(
            self::buildRequest($method, 'index.php', ['r' => 'login/recovery'], $post, [], [
                'HTTP_USER_AGENT' => 'synthetic agent',
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTPS' => 'on',
                'HTTP_ACCEPT' => $html ? 'text/html' : 'application/json',
                'HTTP_X_REQUESTED_WITH' => $ajax ? 'XMLHttpRequest' : '',
            ]),
            $dependencies + [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
                WebTotpRecoveryRepository::class => self::createConfiguredStub(WebTotpRecoveryRepository::class, [
                    'enabledSessionState' => new WebSessionState(null, true, false),
                ]),
                TotpAdministratorReset::class => $reset,
                'webTotpRecoveryEnabled' => true,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }

        return $container->get(Response::class);
    }

    #[TestWith([true, true, true, true])]
    #[TestWith([false, true, true, true])]
    #[TestWith([true, false, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, true, true, false])]
    #[TestWith([true, true, true, true, false])]
    #[TestWith([true, true, true, true, null])]
    #[TestWith([true, true, true, true, true, true])]
    #[TestWith([true, true, false, true, true, true])]
    #[TestWith([true, true, true, true, false, true])]
    #[TestWith([true, true, true, true, null, true])]
    public function testAdministratorRecoveryRequiresEnabledFeatureHttpsCsrfAndConfirmation(
        bool $enabled,
        bool $https,
        bool $csrf,
        bool $confirmed,
        ?bool $administrator = true,
        bool $revokeCodes = false,
    ): void {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        if ($administrator === null) {
            $session->clearAuthentication();
        } else {
            (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
                $session->getPendingLogin(),
                7,
                AuthType::Database,
                static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                function () use ($session, $administrator): LoginResponseDto {
                    $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => $administrator]));
                    $session->setUserProfile($this->getUserProfile());

                    return new LoginResponseDto(LoginStatus::OK);
                },
                static function (): void {},
                $this->completionCookie(),
            );
        }
        $agent = 'synthetic agent';
        $address = '127.0.0.1';
        $token = bin2hex(random_bytes(32));
        $session->setTotpRecoveryCsrf($token);
        $session->setSessionTimeout(600);
        $generation = bin2hex(random_bytes(16));
        $session->setTotpSessionGeneration($generation);
        Session::close();

        $allowed = $enabled && $https && $csrf && $confirmed && $administrator === true;
        $state = $this->createStub(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState($generation, (bool) $administrator, false));
        $reset = $this->createMock(TotpAdministratorReset::class);
        $revocation = $this->createMock(TotpAdministratorCodeRevocation::class);
        $resetExpectation = $reset->expects($allowed && !$revokeCodes ? self::once() : self::never())->method('resetByAdministrator');
        $revokeExpectation = $revocation->expects($allowed && $revokeCodes ? self::once() : self::never())->method('revokeByAdministrator');
        if ($allowed) {
            ($revokeCodes ? $revokeExpectation : $resetExpectation)
                ->with(7, 8, 'verified-user', $address, $generation)->willReturn(true);
        }
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'login/recovery'], [
                'action' => $revokeCodes ? 'revoke-codes' : 'reset-user',
                'csrf' => $csrf ? $token : 'invalid',
                'targetId' => '8',
                'verifiedLogin' => 'verified-user',
                'confirmReset' => $confirmed ? 'yes' : '',
            ], [], [
                'HTTP_USER_AGENT' => $agent,
                'REMOTE_ADDR' => $address,
                'HTTPS' => $https ? 'on' : 'off',
            ]),
            [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
                TotpAdministratorReset::class => $reset,
                TotpAdministratorCodeRevocation::class => $revocation,
                WebTotpRecoveryRepository::class => $state,
                'webTotpRecoveryEnabled' => $enabled,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $body = json_decode((string)$container->get(Response::class)->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($allowed ? 'OK' : 'ERROR', $body['status']);
        self::assertSame($allowed ? true : null, $body['data'][$revokeCodes ? 'codesRevoked' : 'resetPending'] ?? null);
    }

    #[TestWith([false, 'login/recovery'])]
    #[TestWith([true, 'login/challenge'])]
    #[TestWith([false, 'index/index'])]
    #[TestWith([false, 'status/checkRelease'])]
    #[TestWith([false, 'status/checkNotices'])]
    #[TestWith([false, 'account/viewFragment/42'])]
    #[TestWith([false, 'userSettingsManager/indexFragment'])]
    public function testAResetInvalidatesAnExistingSessionEvenAfterEnrollment(bool $pending, string $route): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        if (!$pending) {
            (new WebLoginSession($session, self::createStub(UserService::class)))->completePending(
                $session->getPendingLogin(),
                7,
                AuthType::Database,
                static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                function () use ($session): LoginResponseDto {
                    $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => true]));
                    $session->setUserProfile($this->getUserProfile());

                    return new LoginResponseDto(LoginStatus::OK);
                },
                static function (): void {},
                $this->completionCookie(),
            );
        }
        $oldId = session_id();
        $session->setSessionTimeout(600);
        Session::close();

        $state = $this->createStub(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(random_bytes(16), true, false));
        $state->method('resetMarker')->willReturn(null);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('request');
        $response = $this->dispatchResponse($route, [
            ClientInterface::class => $http,
            WebTotpRecoveryRepository::class => $state,
        ]);
        self::assertSame(403, $response->code());
        if (str_contains($route, 'Fragment')) {
            self::assertSame('1', $response->headers()->get('X-SysPass-Session-Ended'));
            $body = json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $body['status']);
            self::assertStringNotContainsString('renderedMarkup', (string)$response->body());
        }
        session_id($oldId);
        $reopened = new Session();
        $reopened->initialize();
        self::assertFalse($reopened->getAuthCompleted());
        self::assertNull($reopened->getPendingLogin());
        self::assertNull($reopened->getVault());
    }

    public function testCompletionRotatesIdAndTransfersVault(): void
    {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        $oldId = session_id();
        $pending = $session->getPendingLogin();
        $writes = 0;
        $factorCommitted = false;
        $result = (new WebLoginSession($session, self::createStub(UserService::class)))->completePending(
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
            function () use ($session, &$factorCommitted): LoginResponseDto {
                self::assertTrue($factorCommitted);
                self::assertFalse($session->getAuthCompleted());
                $session->setUserData($this->getUserDataDto()->mutate(['isLdap' => false]));

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function () use ($session, $oldId, &$factorCommitted): void {
                self::assertSame($oldId, session_id());
                self::assertFalse($session->getAuthCompleted());
                self::assertSame('synthetic master key', CryptSession::getSessionKey($session));
                $factorCommitted = true;
            },
            $this->completionCookie(),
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
        $webLogin = new WebLoginSession($session, self::createStub(UserService::class));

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
                static function (): void {},
                $this->completionCookie(),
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
            $webLogin = new WebLoginSession($session, self::createStub(UserService::class));
            self::assertNull($session->getPendingLogin());
        }

        $this->expectException(SPException::class);
        $webLogin->completePending(
            $pending,
            7,
            AuthType::Database,
            static fn() => self::fail('A retry reached session preparation'),
            static fn() => self::fail('A retry reached User session loading'),
            static fn() => self::fail('A retry reached factor verification'),
            $this->completionCookie(),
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
            @(new WebLoginSession($session, self::createStub(UserService::class)))->completePending(
                $pending,
                7,
                AuthType::Database,
                static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
                static fn() => self::fail('A failed session handler reached User session loading'),
                static function (): void {},
                $this->completionCookie(),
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

    private function sessionHandlerWithWriteFailure(): SessionHandler
    {
        return new class extends SessionHandler {
            public bool $throwOnSave = false;
            public bool $throwOnReopen = false;
            public bool $reopenFailed = false;
            public ?string $failedId = null;
            public ?string $lastWrittenId = null;

            public function read(string $id): string|false
            {
                if ($this->throwOnReopen && $id === $this->failedId) {
                    $this->throwOnReopen = false;
                    $this->reopenFailed = true;
                    throw new \RuntimeException('synthetic reopen failure');
                }

                return parent::read($id);
            }

            public function write(string $id, string $data): bool
            {
                $written = parent::write($id, $data);
                if ($written) {
                    $this->lastWrittenId = $id;
                }
                if ($this->throwOnSave) {
                    $this->throwOnSave = false;
                    $this->failedId = $id;
                    throw new \RuntimeException('synthetic error after session write');
                }

                return $written;
            }
        };
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGlobalPolicySessionGenerationInvalidatesExistingSessions(bool $pending): void
    {
        $session = new Session();
        $session->initialize();
        $session->setTotpRecoveryEnabledAtLogin(true);
        $session->setTotpPolicySessionGeneration(null);
        if ($pending) {
            $session->setPendingLogin(new \SP\Domain\Auth\Dtos\PendingLogin(7, AuthType::Database, PendingLoginStep::Challenge));
            $session->setSidStartTime(time());
        } else {
            $session->setUserData(UserDto::fromModel(new UserModel(['id' => 7, 'login' => 'user', 'userProfileId' => 1])));
            $session->setAuthCompleted(true);
            $session->setLastActivity(time());
            $session->setSidStartTime(time());
        }
        Session::close();

        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('policySessionGeneration')->willReturn('policy-gen-rotated');
        $policy->method('current')->willReturn(new TotpPolicyState(true, 'policy-gen-rotated'));
        $policy->method('isMandatory')->willReturn(true);

        $route = $pending ? 'login/challenge' : 'index/index';
        $code = $this->dispatch($route, [
            TotpPolicyRepository::class => $policy,
        ]);

        self::assertSame(403, $code);
        $reopened = new Session();
        $reopened->initialize();
        self::assertFalse($reopened->getAuthCompleted());
        self::assertNull($reopened->getPendingLogin());
    }

    #[WithEnvironmentVariable('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED', '0')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMandatoryPolicyEnrollmentCompletesWithoutResetMarker(bool $browser): void
    {
        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('policySessionGeneration')->willReturn('policy-gen-1');
        $policy->method('current')->willReturn(new TotpPolicyState(true, 'policy-gen-1'));
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('sessionGeneration')->with(7)->willReturn('actor-gen-1');
        $state->method('enabledSessionState')->with(7)->willReturn(new WebSessionState('actor-gen-1', false, false));

        $session = new Session();
        $session->initialize();
        $recovery = self::createStub(TotpRecoveryService::class);
        $recovery->method('resetMarker')->willReturn(null);
        $recovery->method('hasEnrollment')->willReturn(false);

        $loginPolicy = new RecoveryPendingLoginPolicy($recovery, true, $policy);
        $result = (new WebLoginSession(
            $session,
            self::createStub(UserService::class),
            $loginPolicy,
            totpState: $state,
            totpRecoveryEnabled: true,
            totpPolicy: $policy,
        ))->afterPrimary(
            7,
            AuthType::Database,
            static fn() => self::fail('Pending enrollment should not load master key without local handoff'),
            static fn() => self::fail('Pending enrollment should not load user session'),
        );
        self::assertSame(LoginStatus::PENDING, $result->getStatus());
        self::assertSame('index.php?r=login/enrollment', $result->getRedirect());
        self::assertSame('actor-gen-1', $session->getTotpSessionGeneration());
        self::assertSame('policy-gen-1', $session->getTotpPolicySessionGeneration());
        $csrf = $session->getCSRF();
        Session::close();

        $issuedCodes = array_map(static fn(int $index): string => sprintf('AAAA-BBBB-%04d', $index), range(1, 10));
        $state->expects(self::once())->method('reserveAttempt')->with(7)->willReturn(true);
        $state->expects(self::once())
            ->method('confirmMandatoryEnrollment')
            ->with(
                self::callback(static fn(TotpEnrollment $e): bool => $e->userId === 7 && $e->active && strlen($e->seed) === 20),
                self::isInt(),
                self::isInt(),
                54321,
                '127.0.0.1',
                'actor-gen-1',
                'policy-gen-1',
                self::isInstanceOf(\Closure::class),
            )
            ->willReturn($issuedCodes);
        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturn(54321);

        $activeSession = null;
        $login = $this->createStub(LoginService::class);
        $login->method('doLogin')->willReturnCallback(static function (?callable $override, ?callable $afterPrimary) use (&$activeSession): LoginResponseDto {
            return $afterPrimary(
                7,
                AuthType::Database,
                static function (callable $persist) use (&$activeSession): void {
                    CryptSession::saveSessionKey('synthetic master key', $activeSession);
                    $persist(static function (): void {});
                },
                static function () use (&$activeSession): LoginResponseDto {
                    $activeSession->setUserData(UserDto::fromModel(new UserModel(['id' => 7, 'login' => 'user', 'userProfileId' => 1])));

                    return new LoginResponseDto(LoginStatus::OK, 'index.php');
                },
            );
        });

        $activeSession = new Session();
        $startContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/enrollment'],
                ['action' => 'start', 'csrf' => $csrf, 'sk' => $csrf],
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            ),
            [
                Context::class => $activeSession,
                SessionHandlerInterface::class => null,
                TotpPolicyRepository::class => $policy,
                TotpRecoveryService::class => $recovery,
                WebTotpRecoveryRepository::class => $state,
                LoginService::class => $login,
            ],
        );
        ob_start();
        try {
            self::runApp($startContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $startPayload = json_decode((string)$startContainer->get(Response::class)->body(), true);
        self::assertSame('OK', $startPayload['status'] ?? null);
        self::assertNotEmpty($startPayload['data']['seed'] ?? null);

        $activeSession = new Session();
        $confirmContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/enrollment'],
                ['action' => 'confirm', 'csrf' => $csrf, 'sk' => $csrf, 'totpCode' => '123456'],
                [],
                ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'] + ($browser ? ['HTTP_ACCEPT' => 'text/html'] : []),
            ),
            [
                Context::class => $activeSession,
                SessionHandlerInterface::class => null,
                TotpPolicyRepository::class => $policy,
                TotpRecoveryService::class => $recovery,
                WebTotpRecoveryRepository::class => $state,
                TotpSeedConfirmation::class => $confirmation,
                LoginService::class => $login,
            ],
        );
        ob_start();
        try {
            self::runApp($confirmContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $confirmResponse = $confirmContainer->get(Response::class);
        if ($browser) {
            $page = new Crawler((string)$confirmResponse->body());
            self::assertSame('Save your recovery codes', $page->filterXPath('//main/h1')->text());
            self::assertStringContainsString('Your authenticator is now enabled.', $page->filterXPath('//main')->text());
            self::assertSame($issuedCodes, $page->filterXPath('//main//ul/li/code')->each(
                static fn(Crawler $code): string => $code->text(),
            ));
            self::assertSame('index.php', $page->selectLink('Continue to sysPass')->attr('href'));
            self::assertCount(0, $page->filterXPath('//script | //*[@data-totp-copy-codes]'));
            self::assertSame("script-src 'none'", $confirmResponse->headers()->get('Content-Security-Policy'));
            self::assertSame('no-store', $confirmResponse->headers()->get('Cache-Control'));

            return;
        }

        $confirmPayload = json_decode((string)$confirmResponse->body(), true);
        self::assertSame('OK', $confirmPayload['status'] ?? null, json_encode($confirmPayload));
        self::assertSame($issuedCodes, $confirmPayload['data']['codes'] ?? []);
    }

    #[WithEnvironmentVariable('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED', '1')]
    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([false, true])]
    #[TestWith([false, false, false])]
    public function testSelfServiceEnrollmentRequiresHttpsCsrfPasswordAndPersistsOnce(
        bool $browser,
        bool $inline = false,
        bool $selfEnrollmentEnabled = true,
    ): void
    {
        if (!$selfEnrollmentEnabled) {
            putenv('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED=0');
        }
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        $session = $this->beginPending(PendingLoginStep::Challenge);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            AuthType::Database,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => false]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $agent = 'synthetic agent';
        $address = '127.0.0.1';
        $session->setSessionTimeout(600);
        $generation = bin2hex(random_bytes(16));
        $session->setTotpSessionGeneration($generation);
        $existingEnrollCsrf = $session->initializeTotpEnrollCsrf();
        Session::close();

        $state = self::createStub(WebTotpRecoveryRepository::class);
        $state->method('hasEnrollment')->willReturn(false);
        $state->method('resetMarker')->willReturn(null);
        $state->method('enabledSessionState')->willReturn(new WebSessionState($generation, false, false));
        $state->method('reserveAttempt')->willReturn(true);
        $enrollmentRepo = self::createStub(TotpEnrollmentRepository::class);
        $enrollmentRepo->method('find')->willReturn(null);

        $passwordVerification = self::createStub(CurrentPasswordVerification::class);
        $passwordVerification->method('verify')->willReturnCallback(
            static fn(int $id, string $password): ?string => ($id === 7 && $password === 'correct-password')
                ? '$2y$10$syntheticverifierhash'
                : null
        );

        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturnCallback(
            static fn(string $seed, string $code): ?int => $code === '123456' ? 98765 : null
        );

        $issuedCodes = array_map(
            static fn(int $i): string => sprintf('v1-0%d-0123456789abcdef0123456789abcdef', $i),
            range(1, 10)
        );
        $selfEnrollment = $this->createMock(TotpSelfEnrollment::class);
        $selfEnrollment->expects(self::exactly($selfEnrollmentEnabled ? 1 : 0))->method('enroll')
            ->willReturnCallback(static function (
                EnrollTotpCommand $command,
                int $confirmedStep,
            ) use ($generation, $issuedCodes): array {
                self::assertSame(7, $command->actorId);
                self::assertSame(20, strlen($command->seed));
                self::assertGreaterThan(0, $command->seedCreatedAt);
                self::assertSame('127.0.0.1', $command->ipAddress);
                self::assertSame($generation, $command->actorSessionGeneration);
                self::assertSame(TotpMutationProof::credentialRevision('$2y$10$syntheticverifierhash'), $command->credentialRevision);
                self::assertSame(98765, $confirmedStep);

                return $issuedCodes;
            });

        $definitions = [
            SessionHandlerInterface::class => null,
            WebTotpRecoveryRepository::class => $state,
            TotpEnrollmentRepository::class => $enrollmentRepo,
            TotpSeedConfirmation::class => $confirmation,
            CurrentPasswordVerification::class => $passwordVerification,
            TotpSelfEnrollment::class => $selfEnrollment,
            'webTotpRecoveryEnabled' => true,
        ];
        $headers = [
            'HTTP_ACCEPT' => $browser ? 'text/html' : 'application/json',
            'HTTP_USER_AGENT' => $agent,
            'REMOTE_ADDR' => $address,
            'HTTPS' => 'on',
        ];
        $inlineData = $inline ? ['inlineEnrollment' => '1'] : [];

        // 1. Discover enrollCsrf from Security tab (browser) or GET login/recovery (JSON)
        $discoverContainer = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                $browser ? ['r' => 'userSettingsManager/indexFragment', 'tab' => 'security'] : ['r' => 'login/recovery'],
                [],
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($discoverContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $discoverBody = (string)$discoverContainer->get(Response::class)->body();
        if ($browser) {
            $discoverBody = $this->settingsMarkup($discoverBody);
        }
        if (!$selfEnrollmentEnabled) {
            $discovery = json_decode($discoverBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $discovery['status']);
            self::assertFalse($discovery['data']['canEnroll']);
            self::assertNotContains('enroll-start', $discovery['data']['actions']);
            $result = $this->requestRecovery('post', [
                'action' => 'enroll-start',
                'csrf' => $existingEnrollCsrf,
                'enrollPassword' => 'correct-password',
            ], self::createStub(TotpAdministratorReset::class), $definitions);
            self::assertSame('ERROR', $result['status']);
            self::assertArrayNotHasKey('seed', $result['data'] ?? []);
            return;
        }
        if ($browser) {
            self::assertStringContainsString('name="action" value="enroll-start"', $discoverBody);
            $security = new Crawler($discoverBody);
            self::assertCount(1, $security->filterXPath(
                '//form[@data-totp-management and @action="index.php?r=login/recovery" and @method="post"]'
                . '//input[@data-totp-setup-candidate and @disabled and not(@value)]'
            ));
            self::assertCount(1, $security->filterXPath(
                '//*[@data-totp-issued-codes and @hidden and @data-sensitive]//ul[@data-totp-code-list and not(*)]'
            ));
            self::assertCount(0, $security->filterXPath(
                '//input[@name="enrollPassword" or @name="totpCode"]/@value | //*[@data-totp-setup]//img[@src]'
            ));
            self::assertSame('Authenticator', $security->filterXPath('//h2[@data-totp-security-heading]')->innerText());
            self::assertSame('Current password', $security->filterXPath('//label[@for="totp-enroll-password"]')->text());
            self::assertCount(1, $security->filterXPath(
                '//input[@id="totp-enroll-password" and @name="enrollPassword" and @type="password"'
                . ' and @autocomplete="current-password" and @required]'
            ));
            self::assertCount(1, $security->filterXPath(
                '//button[@value="enroll-start" and not(@disabled)'
                . ' and contains(concat(" ", normalize-space(@class), " "), " sp-btn-primary ")]'
            ));
            self::assertStringNotContainsString('name="action" value="disable"', $discoverBody);
            self::assertStringNotContainsString('name="action" value="regenerate"', $discoverBody);
            $csrfInput = (new Crawler($discoverBody))->filterXPath(
                '//form[.//button[@name="action" and @value="enroll-start"]]//input[@name="csrf"]'
            );
            self::assertCount(1, $csrfInput);
            $enrollCsrf = $csrfInput->attr('value');
        } else {
            $discoverJson = json_decode($discoverBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $discoverJson['status']);
            self::assertTrue($discoverJson['data']['canEnroll']);
            self::assertFalse($discoverJson['data']['hasEnrollment']);
            self::assertContains('enroll-start', $discoverJson['data']['actions']);
            $enrollCsrf = $discoverJson['data']['enrollCsrf'];
        }
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $enrollCsrf ?? '');

        // 2. Wrong password is rejected
        $wrongPassContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'enroll-start', 'csrf' => $enrollCsrf, 'enrollPassword' => 'wrong-password'] + $inlineData,
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($wrongPassContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $wrongPassBody = (string)$wrongPassContainer->get(Response::class)->body();
        if ($browser) {
            self::assertStringContainsString('role="alert"', $wrongPassBody);
            self::assertStringNotContainsString('data:image/png;base64,', $wrongPassBody);
        } else {
            $wrongPassJson = json_decode($wrongPassBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $wrongPassJson['status']);
            self::assertNull($wrongPassJson['data']['qr'] ?? null);
        }

        // 3. Valid password returns QR/seed with no-store & CSP script-src 'none'
        $startContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'enroll-start', 'csrf' => $enrollCsrf, 'enrollPassword' => 'correct-password'] + $inlineData,
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($startContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $startResponse = $startContainer->get(Response::class);
        $startBody = (string)$startResponse->body();
        self::assertSame('no-store', $startResponse->headers()->get('Cache-Control'));
        if ($browser) {
            self::assertSame("script-src 'none'", $startResponse->headers()->get('Content-Security-Policy'));
            self::assertStringContainsString('Set up your authenticator', $startBody);
            self::assertStringContainsString('data:image/png;base64,', $startBody);
            self::assertStringContainsString('name="action" value="enroll-confirm"', $startBody);
            self::assertStringContainsString('value="' . $enrollCsrf . '"', $startBody);
        } else {
            $startJson = json_decode($startBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $startJson['status']);
            if ($inline) {
                self::assertArrayNotHasKey('seed', $startJson['data']);
                self::assertSame('no-referrer', $startResponse->headers()->get('Referrer-Policy'));
                self::assertStringStartsWith("\x89PNG", base64_decode($startJson['data']['qr'], true));
                $inlineData['enrollmentCandidate'] = $startJson['data']['enrollmentCandidate'];
                self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $inlineData['enrollmentCandidate']);
                $stale = $this->requestRecovery(
                    'post',
                    [
                        'action' => 'enroll-confirm',
                        'csrf' => $enrollCsrf,
                        'totpCode' => '123456',
                        'inlineEnrollment' => '1',
                        'enrollmentCandidate' => str_repeat('0', 64),
                    ],
                    self::createStub(TotpAdministratorReset::class),
                    $definitions,
                );
                self::assertSame('ERROR', $stale['status']);
                self::assertSame(['restartSetup' => true], $stale['data']);
            } else {
                self::assertNotEmpty($startJson['data']['seed']);
            }
        }

        // 4. Wrong TOTP code fails and keeps candidate for retry
        $wrongCodeContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'enroll-confirm', 'csrf' => $enrollCsrf, 'totpCode' => '000000'] + $inlineData,
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($wrongCodeContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $wrongCodeBody = (string)$wrongCodeContainer->get(Response::class)->body();
        if ($browser) {
            self::assertStringContainsString('role="alert"', $wrongCodeBody);
            self::assertStringContainsString('name="action" value="enroll-confirm"', $wrongCodeBody);
        } else {
            $wrongCodeJson = json_decode($wrongCodeBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $wrongCodeJson['status']);
            if ($inline) {
                self::assertSame(['retryConfirmation' => true], $wrongCodeJson['data']);
            }
        }

        $confirmationPost = ['action' => 'enroll-confirm', 'csrf' => $enrollCsrf, 'totpCode' => '123456'] + $inlineData;
        if (!$browser && !$inline) {
            $blockedEnrollment = $this->createMock(TotpSelfEnrollment::class);
            $blockedEnrollment->expects(self::never())->method('enroll');
            putenv('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED=0');
            try {
                $blocked = $this->requestRecovery(
                    'post',
                    $confirmationPost,
                    self::createStub(TotpAdministratorReset::class),
                    [TotpSelfEnrollment::class => $blockedEnrollment] + $definitions,
                );
            } finally {
                putenv('SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED=1');
            }
            self::assertSame('ERROR', $blocked['status']);
            self::assertArrayNotHasKey('codes', $blocked['data'] ?? []);
        }

        // 5. The same confirmation succeeds while optional enrollment is enabled.
        $confirmContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                $confirmationPost,
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($confirmContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $confirmResponse = $confirmContainer->get(Response::class);
        $confirmBody = (string)$confirmResponse->body();
        self::assertSame('no-store', $confirmResponse->headers()->get('Cache-Control'));
        if ($browser) {
            self::assertSame("script-src 'none'", $confirmResponse->headers()->get('Content-Security-Policy'));
            self::assertStringContainsString($issuedCodes[0], $confirmBody);
            self::assertStringContainsString($issuedCodes[9], $confirmBody);
        } else {
            $confirmJson = json_decode($confirmBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $confirmJson['status']);
            self::assertSame($issuedCodes, $confirmJson['data']['codes']);
        }

        // 6. Replay of enroll-confirm is denied because candidate was cleared
        $replayContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                $confirmationPost,
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($replayContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $replayBody = (string)$replayContainer->get(Response::class)->body();
        if ($browser) {
            self::assertStringNotContainsString($issuedCodes[0], $replayBody);
        } else {
            $replayJson = json_decode($replayBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $replayJson['status']);
            self::assertNull($replayJson['data']['codes'] ?? null);
        }
    }

    public function testDisableIsHiddenAndRejectedWhenMandatoryPolicyIsActive(): void
    {
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        $session = $this->beginPending(PendingLoginStep::Challenge);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            AuthType::Database,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => true]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $now = time();
        $binding = hash('sha256', session_id());
        $proof = new TotpMutationProof(
            TotpRecoveryVersion::initial(7),
            $binding,
            TotpMutationPurpose::PasswordAndAuthenticator,
            $now,
            $now,
            TotpMutationProof::credentialRevision('hash'),
        );
        $disableCsrf = $session->initializeTotpDisableCsrf();
        $session->setTotpRecoveryProof($proof);
        $session->setSessionTimeout(600);
        Session::close();

        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('policySessionGeneration')->willReturn(null);
        $policy->method('current')->willReturn(new TotpPolicyState(true, null));

        $state = self::createStub(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState(null, true, false));
        $state->method('hasEnrollment')->willReturn(true);
        $state->method('resetMarker')->willReturn(null);
        $enrollmentRepo = self::createStub(TotpEnrollmentRepository::class);
        $enrollmentRepo->method('find')->willReturn(new TotpEnrollment(7, true, 'synthetic enrolled seed'));

        $disable = $this->createMock(TotpEnrollmentDisable::class);
        $disable->expects(self::never())->method('disable');

        $definitions = [
            SessionHandlerInterface::class => null,
            TotpPolicyRepository::class => $policy,
            WebTotpRecoveryRepository::class => $state,
            TotpEnrollmentRepository::class => $enrollmentRepo,
            TotpEnrollmentDisable::class => $disable,
            'webTotpRecoveryEnabled' => true,
        ];

        $secContainer = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                ['r' => 'userSettingsManager/indexFragment', 'tab' => 'security'],
                [],
                [],
                ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'synthetic agent', 'REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on'],
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($secContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $secHtml = $this->settingsMarkup((string)$secContainer->get(Response::class)->body());
        self::assertStringNotContainsString('name="action" value="disable"', $secHtml);
        self::assertStringContainsString('Authenticator required', $secHtml);

        foreach (['disable', 'disable-user'] as $action) {
            $post = ['action' => $action, 'csrf' => $disableCsrf, 'confirmDisable' => 'yes'];
            if ($action === 'disable-user') {
                $post += ['targetId' => '8', 'verifiedLogin' => 'other'];
            }
            $disableContainer = $this->buildContainer(
                self::buildRequest(
                    'post',
                    'index.php',
                    ['r' => 'login/recovery'],
                    $post,
                    [],
                    ['HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'synthetic agent', 'REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on'],
                ),
                [Context::class => new Session()] + $definitions,
            );
            ob_start();
            try {
                self::runApp($disableContainer);
            } finally {
                ob_end_clean();
                Session::close();
            }
            $json = json_decode((string)$disableContainer->get(Response::class)->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $json['status']);
        }
    }

    #[TestWith([true, true, true, true, true])]
    #[TestWith([true, false, true, true, true])]
    #[TestWith([true, true, false, true, true])]
    #[TestWith([true, true, true, false, true])]
    #[TestWith([true, true, true, true, false])]
    public function testAdministratorRequireUserEnforcesAuthHttpsCsrfAndConfirmation(
        bool $enabled,
        bool $https,
        bool $csrf,
        bool $confirmed,
        bool $administrator,
    ): void {
        $session = $this->beginPending(PendingLoginStep::Challenge);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            AuthType::Database,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session, $administrator): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => $administrator]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $agent = 'synthetic agent';
        $address = '127.0.0.1';
        $token = bin2hex(random_bytes(32));
        $session->setTotpRecoveryCsrf($token);
        $session->setSessionTimeout(600);
        $generation = bin2hex(random_bytes(16));
        $session->setTotpSessionGeneration($generation);
        Session::close();

        $allowed = $enabled && $https && $csrf && $confirmed && $administrator;
        $state = $this->createStub(WebTotpRecoveryRepository::class);
        $state->method('enabledSessionState')->willReturn(new WebSessionState($generation, $administrator, false));
        $requirement = $this->createMock(TotpAdministratorEnrollmentRequirement::class);
        $expectation = $requirement->expects($allowed ? self::once() : self::never())->method('requireByAdministrator');
        if ($allowed) {
            $expectation->with(7, 8, 'unenrolled-user', $address, $generation)->willReturn(true);
        }

        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'login/recovery'], [
                'action' => 'require-user',
                'csrf' => $csrf ? $token : 'invalid',
                'targetId' => '8',
                'verifiedLogin' => 'unenrolled-user',
                'confirmRequire' => $confirmed ? 'yes' : '',
            ], [], [
                'HTTP_USER_AGENT' => $agent,
                'REMOTE_ADDR' => $address,
                'HTTPS' => $https ? 'on' : 'off',
            ]),
            [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
                TotpAdministratorEnrollmentRequirement::class => $requirement,
                WebTotpRecoveryRepository::class => $state,
                'webTotpRecoveryEnabled' => $enabled,
            ],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $body = json_decode((string)$container->get(Response::class)->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($allowed ? 'OK' : 'ERROR', $body['status']);
        self::assertSame($allowed ? true : null, $body['data']['enrollmentRequired'] ?? null);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([false, true])]
    public function testPreservedInactiveEnrollmentOffersActivationAndRequiresProofOfPossession(
        bool $browser,
        bool $recoveryLogin = false,
    ): void
    {
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        $session = $this->beginPending(PendingLoginStep::Challenge);
        (new WebLoginSession($session, self::createStub(UserService::class), totpRecoveryEnabled: true))->completePending(
            $session->getPendingLogin(),
            7,
            AuthType::Database,
            static fn() => CryptSession::saveSessionKey('synthetic master key', $session),
            function () use ($session): LoginResponseDto {
                $session->setUserData($this->getUserDataDto()->mutate(['id' => 7, 'isAdminApp' => false]));
                $session->setUserProfile($this->getUserProfile());

                return new LoginResponseDto(LoginStatus::OK);
            },
            static function (): void {},
            $this->completionCookie(),
        );
        $agent = 'synthetic agent';
        $address = '127.0.0.1';
        $session->setSessionTimeout(600);
        $generation = bin2hex(random_bytes(16));
        $session->setTotpSessionGeneration($generation);
        if ($browser || $recoveryLogin) {
            $now = time();
            $session->setTotpRecoveryProof(new TotpMutationProof(
                TotpRecoveryVersion::initial(7),
                hash('sha256', session_id()),
                $recoveryLogin ? TotpMutationPurpose::Recovery : TotpMutationPurpose::PasswordAndAuthenticator,
                $now,
                $now,
            ));
        }
        Session::close();

        $preservedSeed = str_repeat("\x77", 20);
        $state = self::createStub(WebTotpRecoveryRepository::class);
        $state->method('hasEnrollment')->willReturn(true);
        $state->method('resetMarker')->willReturn(null);
        $state->method('enabledSessionState')->willReturn(new WebSessionState($generation, false, false));
        $state->method('reserveAttempt')->willReturn(true);

        $enrollmentRepo = self::createStub(TotpEnrollmentRepository::class);
        $enrollmentRepo->method('find')->willReturn(new TotpEnrollment(7, false, $preservedSeed));

        $passwordVerification = self::createStub(CurrentPasswordVerification::class);
        $passwordVerification->method('verify')->willReturnCallback(
            static fn(int $id, string $password): ?string => ($id === 7 && $password === 'correct-password')
                ? '$2y$10$syntheticverifierhash'
                : null
        );

        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturnCallback(
            static fn(string $seed, string $code): ?int => ($seed === $preservedSeed && $code === '654321') ? 87654 : null
        );

        $issuedCodes = array_map(
            static fn(int $i): string => sprintf('v1-0%d-fedcba9876543210fedcba9876543210', $i),
            range(1, 10)
        );
        $selfEnrollment = $this->createMock(TotpSelfEnrollment::class);
        $selfEnrollment->expects(self::never())->method('enroll');
        $selfEnrollment->expects(self::once())->method('activateInactive')
            ->with(
                self::callback(static fn(ActivateTotpCommand $command): bool => $command->actorId === 7
                    && $command->credentialRevision === TotpMutationProof::credentialRevision('$2y$10$syntheticverifierhash')
                    && $command->actorSessionGeneration === $generation
                    && $command->ipAddress === '127.0.0.1'),
                87654,
            )
            ->willReturn($issuedCodes);

        $definitions = [
            SessionHandlerInterface::class => null,
            WebTotpRecoveryRepository::class => $state,
            TotpEnrollmentRepository::class => $enrollmentRepo,
            TotpSeedConfirmation::class => $confirmation,
            CurrentPasswordVerification::class => $passwordVerification,
            TotpSelfEnrollment::class => $selfEnrollment,
            'webTotpRecoveryEnabled' => true,
        ];
        $headers = [
            'HTTP_ACCEPT' => $browser ? 'text/html' : 'application/json',
            'HTTP_USER_AGENT' => $agent,
            'REMOTE_ADDR' => $address,
            'HTTPS' => 'on',
        ];

        // 1. Security renders Activate authenticator (not Enable authenticator)
        $discoverContainer = $this->buildContainer(
            self::buildRequest(
                'get',
                'index.php',
                $browser ? ['r' => 'userSettingsManager/indexFragment', 'tab' => 'security'] : ['r' => 'login/recovery'],
                [],
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($discoverContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $discoverBody = (string)$discoverContainer->get(Response::class)->body();
        if ($browser) {
            $discoverBody = $this->settingsMarkup($discoverBody);
            self::assertStringContainsString('name="action" value="activate"', $discoverBody);
            self::assertStringNotContainsString('name="action" value="enroll-start"', $discoverBody);
            $crawler = new Crawler($discoverBody);
            $section = '//section[@data-totp-recovery-codes][.//button[@name="action" and @value="activate"]]';
            self::assertCount(1, $crawler->filterXPath($section));
            self::assertCount(1, $crawler->filterXPath($section . '//*[@data-totp-issued-codes and @hidden]'));
            self::assertCount(0, $crawler->filterXPath($section . '//*[@data-totp-setup]'));
            $csrfInput = $crawler->filterXPath($section . '//form//input[@name="csrf"]');
            self::assertCount(1, $csrfInput);
            $enrollCsrf = $csrfInput->attr('value');
            self::assertStringNotContainsString('name="action" value="regenerate"', $discoverBody);
        } else {
            $discoverJson = json_decode($discoverBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $discoverJson['status']);
            self::assertFalse($discoverJson['data']['canEnroll']);
            self::assertTrue($discoverJson['data']['canActivate']);
            self::assertSame($recoveryLogin, $discoverJson['data']['usedRecoveryCode']);
            self::assertContains('activate', $discoverJson['data']['actions']);
            self::assertNotContains('enroll-start', $discoverJson['data']['actions']);
            self::assertNotContains('regenerate', $discoverJson['data']['actions']);
            $enrollCsrf = $discoverJson['data']['enrollCsrf'];
        }

        // 2. Attempting enroll-start on preserved inactive row is rejected (cannot overwrite seed)
        $overwriteContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'enroll-start', 'csrf' => $enrollCsrf, 'enrollPassword' => 'correct-password'],
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($overwriteContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $overwriteBody = (string)$overwriteContainer->get(Response::class)->body();
        if ($browser) {
            self::assertStringNotContainsString('data:image/png;base64,', $overwriteBody);
        } else {
            $overwriteJson = json_decode($overwriteBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $overwriteJson['status']);
        }

        // 3. Wrong TOTP code is rejected
        $badCodeContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'activate', 'csrf' => $enrollCsrf, 'enrollPassword' => 'correct-password', 'totpCode' => '000000'],
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($badCodeContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $badCodeBody = (string)$badCodeContainer->get(Response::class)->body();
        if ($browser) {
            self::assertStringContainsString('role="alert"', $badCodeBody);
            self::assertStringNotContainsString($issuedCodes[0], $badCodeBody);
        } else {
            $badCodeJson = json_decode($badCodeBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $badCodeJson['status']);
            self::assertSame(['enrollFlow' => true], $badCodeJson['data']);
        }

        // 4. Valid password + live code from preserved seed activates and discloses 10 recovery codes once
        $activateContainer = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'login/recovery'],
                ['action' => 'activate', 'csrf' => $enrollCsrf, 'enrollPassword' => 'correct-password', 'totpCode' => '654321'],
                [],
                $headers,
            ),
            [Context::class => new Session()] + $definitions,
        );
        ob_start();
        try {
            self::runApp($activateContainer);
        } finally {
            ob_end_clean();
            Session::close();
        }
        $activateResponse = $activateContainer->get(Response::class);
        $activateBody = (string)$activateResponse->body();
        self::assertSame('no-store', $activateResponse->headers()->get('Cache-Control'));
        self::assertSame('no-referrer', $activateResponse->headers()->get('Referrer-Policy'));
        if ($browser) {
            self::assertSame("script-src 'none'", $activateResponse->headers()->get('Content-Security-Policy'));
            self::assertStringContainsString($issuedCodes[0], $activateBody);
            self::assertStringContainsString($issuedCodes[9], $activateBody);
        } else {
            $activateJson = json_decode($activateBody, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $activateJson['status']);
            self::assertSame($issuedCodes, $activateJson['data']['codes']);
            self::assertArrayNotHasKey('seed', $activateJson['data']);
            self::assertArrayNotHasKey('qr', $activateJson['data']);
        }
        $session = new Session();
        $session->initialize();
        self::assertFalse($session->hasTotpRecoveryNotice());
        $session->rotateTotpRecovery(hash('sha256', session_id()), 'new-binding', time());
        self::assertFalse($session->hasTotpRecoveryNotice());
        Session::close();
    }

    #[TestWith([AuthType::Ldap, false, PendingLoginStep::Enrollment, 'index.php?r=login/enrollment'])]
    #[TestWith([AuthType::Browser, false, PendingLoginStep::Enrollment, 'index.php?r=login/enrollment'])]
    #[TestWith([AuthType::Database, true, PendingLoginStep::Challenge, 'index.php?r=login/challenge'])]
    #[TestWith([AuthType::Ldap, true, PendingLoginStep::Challenge, 'index.php?r=login/challenge'])]
    public function testMandatoryPolicyRoutesPreservedInactiveToChallengeAndLdapOrBrowserToEnrollment(
        AuthType $provider,
        bool $preservedInactive,
        PendingLoginStep $expectedStep,
        string $expectedRedirect,
    ): void {
        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('policySessionGeneration')->willReturn('policy-gen-1');
        $policy->method('current')->willReturn(new TotpPolicyState(true, 'policy-gen-1'));

        $recovery = self::createStub(TotpRecoveryService::class);
        $recovery->method('resetMarker')->willReturn(null);
        $recovery->method('hasEnrollment')->willReturn($preservedInactive);
        $recovery->method('hasActiveEnrollment')->willReturn(false);

        $session = new Session();
        $session->initialize();
        $loginPolicy = new RecoveryPendingLoginPolicy($recovery, true, $policy);
        $result = (new WebLoginSession(
            $session,
            self::createStub(UserService::class),
            $loginPolicy,
            totpRecoveryEnabled: true,
            totpPolicy: $policy,
        ))->afterPrimary(
            7,
            $provider,
            static fn() => self::fail('Mandatory pending login should not load master key'),
            static fn() => self::fail('Mandatory pending login should not load user session'),
        );

        self::assertSame(LoginStatus::PENDING, $result->getStatus());
        self::assertSame($expectedRedirect, $result->getRedirect());
        self::assertSame($expectedStep, $session->getPendingLogin()?->step);
        self::assertSame($provider, $session->getPendingLogin()?->provider);
        self::assertSame('policy-gen-1', $session->getTotpPolicySessionGeneration());
        Session::close();
    }

    private function completionCookie(): string
    {
        return $_COOKIE[SessionLifecycleHandler::completionCookieName()] = bin2hex(random_bytes(32));
    }

    private function beginPending(
        PendingLoginStep $step,
        ?SessionHandlerInterface $handler = null,
        bool $recoveryEnabled = true,
        AuthType $provider = AuthType::Database,
    ): Session
    {
        $session = new Session($handler);
        $session->initialize();
        $policy = self::createStub(PendingLoginPolicy::class);
        $policy->method('requiredStep')->willReturn($step);
        $result = (new WebLoginSession($session, self::createStub(UserService::class), $policy, totpRecoveryEnabled: $recoveryEnabled))->afterPrimary(
            7,
            $provider,
            static fn() => self::fail('A pending login attempted to load the master key'),
            static fn() => self::fail('A pending login attempted to load the User session'),
        );
        self::assertSame(LoginStatus::PENDING, $result->getStatus());

        return $session;
    }

    private function dispatch(string $route, array $definitions = [], string $method = 'get'): int
    {
        return (int)$this->dispatchResponse($route, $definitions, $method)->code();
    }

    private function dispatchResponse(string $route, array $definitions = [], string $method = 'get'): Response
    {
        $container = $this->buildContainer(
            self::buildRequest($method, 'index.php', ['r' => $route], [], [], ['REMOTE_ADDR' => '127.0.0.1']),
            $definitions + [Context::class => new Session(), SessionHandlerInterface::class => null],
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
            Session::close();
        }

        return $container->get(Response::class);
    }

    protected function tearDown(): void
    {
        SessionLifecycleHandler::destroyIfActive();
        unset($_COOKIE[SessionLifecycleHandler::completionCookieName()]);
        parent::tearDown();
    }

    private function settingsMarkup(string $body): string
    {
        $response = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $response['status']);
        $markup = $response['data']['renderedMarkup'];
        self::assertStringContainsString('data-sp-view="user-settings"', $markup);
        self::assertStringNotContainsString('id="content"', $markup);
        return $markup;
    }
}
