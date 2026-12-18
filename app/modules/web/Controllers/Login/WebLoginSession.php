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

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Crypt\Session as CryptSession;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\PendingLogin;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Ports\UserService;
use Throwable;

use function SP\__u;

final class WebLoginSession
{
    public function __construct(
        private readonly SessionContext $session,
        private readonly UserService $users,
        private readonly ?PendingLoginPolicy $policy = null,
        private readonly ?CsrfHandler $csrf = null,
        private readonly ?WebTotpRecoveryRepository $totpState = null,
        private readonly bool $totpRecoveryEnabled = false,
        private readonly ?LocalTotpChallenge $localChallenge = null,
        private readonly ?TotpPolicyRepository $totpPolicy = null,
    ) {
    }

    /** @param array{login:string,dn:string,directoryId:string}|null $ldapIdentity */
    public function afterPrimary(
        int $userId,
        AuthType $provider,
        callable $loadKey,
        callable $loadUser,
        ?UserDto $user = null,
        bool $unlockRequired = false,
        ?array $ldapIdentity = null,
    ): LoginResponseDto {
        $primaryAt = time();
        try {
            if ($this->session instanceof Session && $this->session->getPendingLogin() !== null) {
                throw SPException::error(__u('Login already pending'));
            }

            $generation = $this->enabledUserSessionGeneration($userId);
            $policyGeneration = $this->totpPolicy?->policySessionGeneration();
            $step = $this->policy?->requiredStep(
                $userId, $provider, fn(callable $inspect): bool => $this->inspectWithKey($loadKey, $inspect)
            );

            if ($step !== null) {
                if (!$this->session instanceof Session || session_status() !== PHP_SESSION_ACTIVE) {
                    throw SPException::error(__u('Session cannot be initialized'));
                }
                $this->session->clearAuthentication();
                SessionLifecycleHandler::regenerate();
                $this->session->setSidStartTime(time());
                $pending = new PendingLogin($userId, $provider, $step);
                $this->session->setPendingLogin($pending);
                $this->session->setPendingUnlockRequired($unlockRequired);
                $this->session->setTotpSessionGeneration($generation);
                $this->session->setTotpPolicySessionGeneration($policyGeneration);
                $this->session->setTotpRecoveryEnabledAtLogin($this->totpRecoveryEnabled);
                $this->session->setCSRF(bin2hex(random_bytes(32)));
                if ($this->totpRecoveryEnabled && $user !== null) {
                    $this->localChallenge?->issue($this->session, $pending, $user, $loadKey, $primaryAt, $ldapIdentity);
                    if ($step === PendingLoginStep::Enrollment && $this->session->getPendingKeyHandle() === null) {
                        // Surface the credential prompt before redirecting to the restricted form.
                        $this->inspectWithKey($loadKey, static fn(): bool => true);
                    }
                }

                return LoginResponseDto::pending(self::urlFor($step));
            }
        } catch (Throwable $e) {
            $this->session->invalidate();
            throw $e;
        }

        return $this->finish($userId, $generation, $policyGeneration, $loadKey, $loadUser);
    }

    /** @param callable(): bool $inspect */
    private function inspectWithKey(callable $loadKey, callable $inspect): bool
    {
        if (!$this->session instanceof Session || session_status() !== PHP_SESSION_ACTIVE) {
            throw SPException::error(__u('Session cannot be initialized'));
        }

        $result = false;
        $this->session->stageVault(static function () use ($loadKey, $inspect, &$result): void {
            $loadKey(static function (): void {});
            $result = $inspect();
        });

        return $result;
    }

    /**
     * Run completion under the active session lock. A challenge caller must supply
     * fresh primary authentication, binding it to the pending User and provider,
     * and verify the factor. The verification callback runs with
     * the staged key before session rotation or any deferred wrapper write.
     */
    public function completePending(
        PendingLogin $pending,
        int $userId,
        AuthType $provider,
        callable $loadKey,
        callable $loadUser,
        callable $verifyFactor,
        #[\SensitiveParameter] string $completionCookie,
    ): LoginResponseDto {
        if ($pending->userId !== $userId || $pending->provider !== $provider) {
            $this->session->invalidate();
            throw SPException::error(__u('Wrong login'));
        }

        $generation = $this->session instanceof Session ? $this->session->getTotpSessionGeneration() : null;
        $policyGeneration = $this->session instanceof Session ? $this->session->getTotpPolicySessionGeneration() : null;

        return $this->finish($userId, $generation, $policyGeneration, $loadKey, $loadUser, $pending, $verifyFactor, $completionCookie);
    }

    private function finish(
        int $userId,
        ?string $generation,
        ?string $policyGeneration,
        callable $loadKey,
        callable $loadUser,
        ?PendingLogin $pending = null,
        ?callable $verifyFactor = null,
        #[\SensitiveParameter] ?string $completionCookie = null,
    ): LoginResponseDto {
        try {
            if (!$this->session instanceof Session || session_status() !== PHP_SESSION_ACTIVE
                || $this->session->getPendingLogin() !== $pending
            ) {
                throw SPException::error(__u('Session cannot be initialized'));
            }

            $this->session->clearAuthentication();
            $persistWrapper = null;
            $vault = $this->session->stageVault(static function () use ($loadKey, &$persistWrapper, $verifyFactor): void {
                $loadKey(static function (callable $persist) use (&$persistWrapper): void {
                    $persistWrapper = $persist;
                });
                if ($verifyFactor !== null) {
                    $verifyFactor();
                }
            });
            if (($this->totpState !== null && $generation !== $this->enabledUserSessionGeneration($userId))
                || ($this->totpPolicy !== null && $policyGeneration !== $this->totpPolicy->policySessionGeneration())
            ) {
                throw SPException::error(__u('Your session has changed. Sign in again.'));
            }
            CryptSession::reKey($this->session, $vault);
            $response = $loadUser();
            $this->csrf?->initialize();
            if ($persistWrapper !== null) {
                $persistWrapper();
            }
            // Enrollment can persist the wrapper during factor verification.
            $sessionUser = $this->session->getUserData();
            if ($sessionUser->isLdap && ($persistWrapper !== null || $pending?->step === PendingLoginStep::Enrollment)) {
                $lastUpdateMPass = $this->users->getById($userId)->getLastUpdateMPass();
                if ($lastUpdateMPass === null) {
                    throw SPException::error(__u('Session cannot be initialized'));
                }
                $this->session->setUserData($sessionUser->mutate(['lastUpdateMPass' => $lastUpdateMPass]));
            }
            $this->session->setStartActivity(time());
            $this->session->setLastActivity(time());
            $this->session->setTotpSessionGeneration($generation);
            $this->session->setTotpPolicySessionGeneration($policyGeneration);
            $this->session->setTotpRecoveryEnabledAtLogin($this->totpRecoveryEnabled);
            if ($completionCookie !== null) {
                $this->session->requireCompletionCookie($completionCookie);
            }
            $this->session->setAuthCompleted(true);

            return $response;
        } catch (Throwable $e) {
            $this->session->invalidate();
            throw $e;
        }
    }

    private function enabledUserSessionGeneration(int $userId): ?string
    {
        try {
            return $this->totpState?->sessionGeneration($userId, requireEnabledUser: true);
        } catch (NoSuchItemException) {
            throw SPException::error(__u('Your session has changed. Sign in again.'));
        }
    }

    private static function urlFor(PendingLoginStep $step): string
    {
        return match ($step) {
            PendingLoginStep::Challenge => 'index.php?r=login/challenge',
            PendingLoginStep::Enrollment => 'index.php?r=login/enrollment',
        };
    }
}
