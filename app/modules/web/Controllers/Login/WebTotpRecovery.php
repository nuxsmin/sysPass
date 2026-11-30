<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use Klein\Klein;
use ParagonIE\ConstantTime\Base32;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\PendingLogin;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Ports\LoginService;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\ResetTotpByAdministratorUseCase;
use Throwable;

use function SP\__u;

final readonly class WebTotpRecovery
{
    public function __construct(
        private bool $enabled,
        private Klein $router,
        private RequestService $request,
        private LoginService $login,
        private WebLoginSession $sessions,
        private TotpRecoveryService $recovery,
        private MasterKeyStore $keys,
        private CryptInterface $crypt,
        private ResetTotpByAdministratorUseCase $administratorReset,
        private SessionLifecycleHandler $sessionLifecycle,
        private ConfigFileService $config,
        private ?LocalTotpChallenge $localChallenge = null,
    ) {
    }

    public function pending(Session $session, PendingLogin $pending): ActionResponse
    {
        if (!$this->enabled) {
            return $this->request->getMethod() === Method::GET
                ? ActionResponse::ok('', ['pending' => true])
                : $this->denied();
        }
        if ($this->request->isHttps() !== true) {
            return ActionResponse::error(__u('HTTPS is required for authenticator recovery'));
        }

        if ($this->request->getMethod() === Method::GET) {
            return ActionResponse::ok('', [
                'pending' => true,
                'csrf' => $session->getCSRF(),
                'factorOnly' => $session->getPendingKeyHandle() !== null,
                'actions' => $pending->step === PendingLoginStep::Challenge ? ['authenticator', 'recover'] : ['start', 'confirm'],
            ] + $this->credentialFields($session, $pending));
        }

        try {
            if (!$this->validPost($session->getCSRF()) || $session->getSidStartTime() <= time() - 300) {
                return $this->denied();
            }
            $action = $this->request->analyzeString('action');
            return match ([$pending->step, $action]) {
                [PendingLoginStep::Challenge, 'recover'] => $this->finishChallenge($session, $pending, true),
                [PendingLoginStep::Challenge, 'authenticator'] => $this->finishChallenge($session, $pending, false),
                [PendingLoginStep::Enrollment, 'start'] => $this->startReset($session, $pending),
                [PendingLoginStep::Enrollment, 'confirm'] => $this->confirmReset($session, $pending),
                default => $this->denied(),
            };
        } catch (Throwable) {
            return $this->denied();
        }
    }

    public function manage(Session $session): ActionResponse
    {
        $user = $session->getUserData();
        $userId = $user->id;
        if (!$this->enabled || !$session->isLoggedIn() || !$session->getAuthCompleted() || $userId === null) {
            return $this->denied();
        }
        if ($this->request->isHttps() !== true) {
            return ActionResponse::error(__u('HTTPS is required for authenticator recovery'));
        }

        $binding = $this->binding();
        try {
            if ($this->request->getMethod() === Method::GET) {
                $actions = $user->isAdminApp === true ? ['reset-user'] : [];
                $proof = $session->getTotpRecoveryProof();
                $now = time();
                if ($proof?->permits($userId, $binding, TotpMutationPurpose::Regenerate, $now)) {
                    $actions[] = 'regenerate';
                }
                if ($proof?->permits($userId, $binding, TotpMutationPurpose::Replace, $now)) {
                    array_push($actions, 'start', 'confirm');
                }

                $hasEnrollment = $this->recovery->hasEnrollment($userId);
                if ($actions === [] && !$hasEnrollment) {
                    return $this->denied();
                }
                $token = $session->getTotpRecoveryCsrf();
                if ($token === null) {
                    $token = bin2hex(random_bytes(32));
                    $session->setTotpRecoveryCsrf($token);
                }

                return ActionResponse::ok('', [
                    'actions' => $actions,
                    'csrf' => $token,
                    'hasEnrollment' => $hasEnrollment,
                    'usedRecoveryCode' => $proof?->usedRecoveryCode() ?? false,
                ]);
            }
            if (!$this->validPost($session->getTotpRecoveryCsrf())) {
                return $this->denied();
            }
            $action = $this->request->analyzeString('action');
            if ($action === 'reset-user') {
                return $user->isAdminApp === true
                    ? $this->resetUser($userId, $session->getTotpSessionGeneration())
                    : $this->denied();
            }
            $proof = $session->getTotpRecoveryProof();
            $purpose = $action === 'regenerate' ? TotpMutationPurpose::Regenerate : TotpMutationPurpose::Replace;
            if ($proof === null || !$proof->permits($userId, $binding, $purpose, time())) {
                return $this->denied();
            }
            if ($action === 'start') {
                $seed = $this->startCandidate($session, null);
                $this->persistSession($session);

                return ActionResponse::ok('', ['seed' => $seed]);
            }

            $codes = match ($action) {
                'regenerate' => $this->recovery->regenerate($userId, $binding, $proof),
                'confirm' => $this->confirmReplacement($session, $userId, $binding, $proof),
                default => null,
            };
            if ($codes === null) {
                return $this->denied();
            }

            $session->setTotpRecoveryProof(null);
            $session->setTotpCandidate(null);
            $this->persistSession($session);

            return ActionResponse::ok('', ['codes' => $codes]);
        } catch (Throwable) {
            return $this->denied();
        }
    }

    private function resetUser(int $actorId, ?string $actorSessionGeneration): ActionResponse
    {
        $targetId = filter_var($this->request->analyzeUnsafeString('targetId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $login = $this->request->analyzeUnsafeString('verifiedLogin');
        if ($targetId === false || $login === null || $login === '' || mb_strlen($login) > 50
            || $this->request->analyzeString('confirmReset') !== 'yes'
        ) {
            return $this->denied();
        }

        $peer = $this->request->getServer('REMOTE_ADDR');
        $this->administratorReset->execute(new ResetTotpByAdministratorCommand(
            $actorId,
            $targetId,
            $login,
            filter_var($peer, FILTER_VALIDATE_IP) === false ? '' : $peer,
            $actorSessionGeneration,
        ));
        return ActionResponse::ok('', ['resetPending' => true]);
    }

    private function finishChallenge(Session $session, PendingLogin $pending, bool $usingRecoveryCode): ActionResponse
    {
        if ($session->getPendingKeyHandle() !== null) {
            return $this->finishLocalChallenge($session, $pending, $usingRecoveryCode);
        }

        $cookie = bin2hex(random_bytes(32));
        $version = null;
        $primaryAt = $factorAt = 0;
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey, callable $loadUser
        ) use ($pending, $usingRecoveryCode, &$version, &$primaryAt, &$factorAt, $cookie): LoginResponseDto {
            $primaryAt = time();

            return $this->sessions->completePending(
                $pending, $userId, $provider, $loadKey, $loadUser,
                function () use ($userId, $usingRecoveryCode, &$version, &$factorAt): void {
                    $code = $this->request->analyzeUnsafeString('verificationCode')
                        ?? $this->request->analyzeUnsafeString($usingRecoveryCode ? 'recoveryCode' : 'totpCode')
                        ?? '';
                    $version = $usingRecoveryCode
                        ? $this->recovery->recover($userId, $code)
                        : $this->recovery->verifyAuthenticator($userId, $code);
                    if ($version === null) {
                        throw SPException::error(__u('Recovery verification failed'));
                    }
                    $factorAt = time();
                },
                $cookie,
            );
        });

        if ($version === null || !$session->getAuthCompleted()) {
            return $this->denied();
        }

        $session->setTotpRecoveryProof(new TotpMutationProof(
            $version, $this->binding(),
            $usingRecoveryCode ? TotpMutationPurpose::Recovery : TotpMutationPurpose::Regenerate,
            $primaryAt, $factorAt
        ));
        $this->persistCompletedSession($session, $cookie);

        return $this->challengeSuccess($response);
    }

    private function finishLocalChallenge(Session $session, PendingLogin $pending, bool $usingRecoveryCode): ActionResponse
    {
        if ($this->localChallenge === null) {
            return $this->denied();
        }
        $claim = $this->localChallenge->claim($session, $pending);
        try {
            $id = $pending->userId;
            $expected = $claim['version'];
            $this->localChallenge->revalidate($pending, $claim['revision']);
            $verified = null;
            $loadKey = fn() => $this->keys->set($claim['key']);
            $session->stageVault(function () use ($loadKey, $id, $expected, $usingRecoveryCode, &$verified): void {
                // The validated store checks the current persisted master password under the request lock.
                $loadKey();
                if ($this->recovery->resetMarker($id) !== null || !$this->recovery->hasActiveEnrollment($id)) {
                    return;
                }
                $code = $this->request->analyzeUnsafeString('verificationCode') ?? '';
                $verified = $usingRecoveryCode
                    ? $this->recovery->recover($id, $code, $expected)
                    : $this->recovery->verifyAuthenticator($id, $code, $expected);
            });
            if ($verified === null) {
                throw SPException::error(__u('Recovery verification failed'));
            }
            $factorAt = time();
            $cookie = bin2hex(random_bytes(32));
            $response = $this->localChallenge->persist($verified, function () use (
                $session, $pending, $claim, $id, $loadKey, $cookie, $verified, $usingRecoveryCode, $factorAt
            ): LoginResponseDto {
                $user = $this->localChallenge->revalidate($pending, $claim['revision']);
                if ($claim['issued'] <= time() - UatPendingKeyStore::LIFETIME) {
                    throw SPException::error(__u('Recovery verification failed'));
                }
                $response = $this->sessions->completePending(
                    $pending, $id, AuthType::Database, $loadKey,
                    fn() => $this->localChallenge->establish($user),
                    static function (): void {},
                    $cookie,
                );
                $session->setTotpRecoveryProof(new TotpMutationProof(
                    $verified, $this->binding(),
                    $usingRecoveryCode ? TotpMutationPurpose::Recovery : TotpMutationPurpose::Regenerate,
                    $claim['issued'], $factorAt,
                ));
                $this->persistSession($session);

                return $response;
            });
            $this->deliverCompletionCookie($cookie);
            $this->localChallenge->recordSuccess($id);

            return $this->challengeSuccess($response);
        } catch (Throwable $failure) {
            try {
                $session->invalidate();
            } finally {
                $this->retireSessionCookie();
            }
            throw $failure;
        }
    }

    private function challengeSuccess(LoginResponseDto $response): ActionResponse
    {
        return ActionResponse::ok('', [
            'url' => $response->getRedirect(),
        ]);
    }

    private function startReset(Session $session, PendingLogin $pending): ActionResponse
    {
        if ($session->getPendingKeyHandle() !== null) {
            if ($this->localChallenge === null || ($marker = $this->recovery->resetMarker($pending->userId)) === null) {
                return $this->denied();
            }
            $claim = $this->localChallenge->enrollment($session, $pending, consume: false);
            $this->localChallenge->revalidate($pending, $claim['revision']);
            $this->localChallenge->verifyTemporaryGrant($claim['temporaryGrant']);
            $seed = null;
            $session->stageVault(function () use ($session, $claim, $marker, &$seed): void {
                $this->keys->set($claim['key']);
                $seed = $this->startCandidate($session, $marker);
            });
            $this->persistSession($session);

            return ActionResponse::ok('', ['seed' => $seed, 'factorOnly' => true]);
        }

        $seed = null;
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey
        ) use ($session, $pending, &$seed): LoginResponseDto {
            if ($pending !== $session->getPendingLogin() || $pending->userId !== $userId || $pending->provider !== $provider
                || ($marker = $this->recovery->resetMarker($userId)) === null
            ) {
                throw SPException::error(__u('Recovery verification failed'));
            }

            $session->stageVault(function () use ($session, $loadKey, $marker, &$seed): void {
                // A prepared primary credential wrapper is persisted only by completed login.
                $loadKey(static function (): void {});
                $seed = $this->startCandidate($session, $marker);
            });

            return LoginResponseDto::pending('index.php?r=login/enrollment');
        });

        if (!$response->isPending() || $seed === null) {
            return $this->denied();
        }
        $this->persistSession($session);

        return ActionResponse::ok('', ['seed' => $seed] + $this->credentialFields($session, $pending));
    }

    /** @return array{primaryRequired: bool, unlockRequired: bool} */
    private function credentialFields(Session $session, PendingLogin $pending): array
    {
        $config = $this->config->getConfigData();
        $automatic = $pending->provider === AuthType::Browser
            && $config->isAuthBasicEnabled() && $config->isAuthBasicAutoLoginEnabled();

        return [
            'primaryRequired' => $session->getPendingKeyHandle() === null && !$automatic,
            'unlockRequired' => $session->getPendingKeyHandle() === null && $session->isPendingUnlockRequired(),
        ];
    }

    private function confirmReset(Session $session, PendingLogin $pending): ActionResponse
    {
        $candidate = $session->getTotpCandidate();
        if ($candidate === null || $candidate['marker'] === null) {
            return $this->denied();
        }

        if ($session->getPendingKeyHandle() !== null) {
            return $this->confirmLocalReset($session, $pending, $candidate);
        }

        $cookie = bin2hex(random_bytes(32));
        $codes = null;
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey, callable $loadUser
        ) use ($pending, $candidate, &$codes, $cookie): LoginResponseDto {
            $primaryAt = time();
            $wrapper = null;

            return $this->sessions->completePending(
                $pending, $userId, $provider,
                static function () use ($loadKey, &$wrapper): void {
                    $loadKey(static function (callable $persist) use (&$wrapper): void {
                        $wrapper = $persist;
                    });
                },
                $loadUser,
                function () use ($candidate, $userId, $primaryAt, &$codes, &$wrapper): void {
                    $codes = $this->verifyReset($userId, $candidate, $primaryAt, $wrapper);
                },
                $cookie,
            );
        });

        if ($codes === null || !$session->getAuthCompleted()) {
            return $this->denied();
        }
        $this->persistCompletedSession($session, $cookie);

        return ActionResponse::ok('', ['url' => $response->getRedirect(), 'codes' => $codes]);
    }

    /** @param array{binding:string, marker:string, createdAt:int, payload:string, key:string} $candidate */
    private function confirmLocalReset(Session $session, PendingLogin $pending, #[\SensitiveParameter] array $candidate): ActionResponse
    {
        if ($this->localChallenge === null) {
            return $this->denied();
        }
        $claim = $this->localChallenge->enrollment($session, $pending, consume: true);
        $id = $pending->userId;
        $cookie = bin2hex(random_bytes(32));
        $codes = null;
        $user = $this->localChallenge->revalidate($pending, $claim['revision']);
        $this->localChallenge->verifyTemporaryGrant($claim['temporaryGrant']);
        $this->localChallenge->verifyEnrollmentProvider($pending, $claim['ldapIdentity']);
        $commit = function () use ($pending, $claim, &$user): void {
            $user = $this->localChallenge->revalidate($pending, $claim['revision']);
            if ($claim['wrapper'] !== null) {
                $this->localChallenge->persistEnrollmentWrapper($user, $claim['wrapper'], $claim['temporaryGrant']);
            }
        };
        $response = $this->sessions->completePending(
            $pending,
            $id,
            $pending->provider,
            fn() => $this->keys->set($claim['key']),
            function () use (&$user): LoginResponseDto {
                return $this->localChallenge->establish($user);
            },
            function () use ($id, $candidate, $claim, $commit, &$codes): void {
                $codes = $this->verifyReset($id, $candidate, $claim['issued'], $commit);
            },
            $cookie,
        );
        $this->persistCompletedSession($session, $cookie);
        $this->localChallenge->recordSuccess($id);

        return ActionResponse::ok('', ['url' => $response->getRedirect(), 'codes' => $codes]);
    }

    /**
     * @param array{binding:string, marker:string, createdAt:int, payload:string, key:string} $candidate
     * @param (callable(): void)|null $wrapper
     * @return list<string>
     */
    private function verifyReset(int $userId, #[\SensitiveParameter] array $candidate, int $primaryAt, ?callable $wrapper): array
    {
        return $this->recovery->confirmReset(
            $userId, $candidate['marker'], $primaryAt, $candidate['createdAt'],
            $this->candidateSeed($candidate), $this->request->analyzeUnsafeString('totpCode') ?? '',
            $wrapper,
        ) ?? throw SPException::error(__u('Recovery verification failed'));
    }

    private function startCandidate(Session $session, ?string $marker): string
    {
        $seed = random_bytes(20);
        $password = $this->keys->get();
        $key = $this->crypt->makeSecuredKey($password);
        if (!is_string($key)) {
            throw SPException::error(__u('Unable to prepare enrollment'));
        }
        $session->setTotpCandidate([
            'binding' => $this->binding(),
            'marker' => $marker,
            'createdAt' => time(),
            'payload' => $this->crypt->encrypt($seed, $key, $password),
            'key' => $key,
        ]);

        return Base32::encodeUpperUnpadded($seed);
    }

    /** @param array{binding:string, marker:?string, createdAt:int, payload:string, key:string} $candidate */
    private function candidateSeed(#[\SensitiveParameter] array $candidate): string
    {
        $now = time();
        if ($candidate['createdAt'] > $now || $candidate['createdAt'] <= $now - 300
            || !hash_equals($candidate['binding'], $this->binding())
        ) {
            throw SPException::error(__u('Recovery verification failed'));
        }

        return $this->crypt->decrypt($candidate['payload'], $candidate['key'], $this->keys->get());
    }

    /** @return list<string>|null */
    private function confirmReplacement(Session $session, int $userId, string $binding, TotpMutationProof $proof): ?array
    {
        $candidate = $session->getTotpCandidate();
        if ($candidate === null || $candidate['marker'] !== null) {
            return null;
        }

        return $this->recovery->replace(
            $userId, $binding, $proof, $this->candidateSeed($candidate),
            $this->request->analyzeUnsafeString('totpCode') ?? '',
        );
    }

    private function validPost(#[\SensitiveParameter] ?string $token): bool
    {
        return $this->request->getMethod() === Method::POST
            && session_status() === PHP_SESSION_ACTIVE
            && $token !== null
            && hash_equals($token, $this->request->getHeader('X-CSRF') ?: ($this->request->analyzeString('csrf') ?? ''));
    }

    private function binding(): string
    {
        return hash('sha256', session_id());
    }

    private function persistCompletedSession(Session $session, #[\SensitiveParameter] string $cookie): void
    {
        $this->persistSession($session);
        try {
            $this->deliverCompletionCookie($cookie);
        } catch (Throwable $failure) {
            $session->clearAuthentication();
            throw $failure;
        }
    }

    private function deliverCompletionCookie(#[\SensitiveParameter] string $cookie): void
    {
        if (!$this->sessionLifecycle->issueCompletionCookie($cookie)) {
            $this->retireSessionCookie();
            throw SPException::error(__u('Session cannot be saved'));
        }
    }

    private function persistSession(Session $session): void
    {
        if (!SessionLifecycleHandler::commitChecked()) {
            $session->clearAuthentication();
            try {
                // Rebind to the stored session after PHP has closed the original context.
                $failedSession = new Session();
                $failedSession->initialize();
                $failedSession->invalidate();
            } finally {
                $this->retireSessionCookie();
            }
            throw SPException::error(__u('Session cannot be saved'));
        }
    }

    private function retireSessionCookie(): void
    {
        SessionLifecycleHandler::retireCompletionCookie();
        $name = session_name();
        // Remove any live session ID queued by PHP, while preserving unrelated cookies.
        $otherCookies = [];
        $hasSessionCookie = false;
        foreach (headers_list() as $header) {
            if (strncasecmp($header, 'Set-Cookie:', 11) !== 0) {
                continue;
            }
            if (str_starts_with(ltrim(substr($header, 11)), $name . '=')) {
                $hasSessionCookie = true;
            } else {
                $otherCookies[] = $header;
            }
        }
        if ($hasSessionCookie) {
            header_remove('Set-Cookie');
            foreach ($otherCookies as $header) {
                header($header, false);
            }
        }

        $params = session_get_cookie_params();
        $this->router->response()->cookie(
            $name,
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly'],
        );
    }

    private function denied(): ActionResponse
    {
        return ActionResponse::error(__u('Recovery verification failed'));
    }
}
