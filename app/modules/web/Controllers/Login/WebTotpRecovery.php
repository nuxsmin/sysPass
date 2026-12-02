<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use Klein\Klein;
use ParagonIE\ConstantTime\Base32;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Context\TotpDisableConfirmation;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\PendingLogin;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Ports\CurrentPasswordVerification;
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
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\UseCases\DisableTotpUseCase;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\ResetTotpByAdministratorUseCase;
use SP\Domain\Totp\UseCases\Dtos\RevokeTotpCodesByAdministratorCommand;
use SP\Domain\Totp\UseCases\RevokeTotpCodesByAdministratorUseCase;
use SP\Domain\User\Dtos\UserDto;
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
        private TotpManagementOptions $managementOptions,
        private RevokeTotpCodesByAdministratorUseCase $administratorRevocation,
        private TotpRecoveryRepository $recoverySets,
        private DisableTotpUseCase $disableTotp,
        private CurrentPasswordVerification $passwordVerification,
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
        if ($this->request->getMethod() === Method::GET) {
            return $this->managementOptions->read($session);
        }

        $user = $session->getUserData();
        $userId = $user->id;
        if (!$this->enabled || !$session->isLoggedIn() || !$session->getAuthCompleted() || $userId === null) {
            return $this->denied();
        }
        if ($this->request->isHttps() !== true) {
            return ActionResponse::error(__u('HTTPS is required for authenticator recovery'));
        }

        $binding = $this->binding();
        $action = $this->request->analyzeString('action');
        try {
            $administratorAction = in_array($action, ['reset-user', 'revoke-codes', 'disable-user'], true);
            $disable = $action === 'disable' || $action === 'disable-user';
            if (!$this->validPost($session->getTotpRecoveryCsrf(), $administratorAction || $disable)
                && !($disable && $this->validPost($session->getTotpDisableCsrf(), true))
            ) {
                return $action === 'disable' ? $this->disableError(false) : $this->denied();
            }
            if ($disable) {
                return $this->disable($session, $userId, $binding, $action === 'disable-user');
            }
            if ($administratorAction) {
                return $user->isAdminApp === true
                    ? $this->administratorRecovery($userId, $session->getTotpSessionGeneration(), $action === 'reset-user')
                    : $this->denied();
            }
            $proof = $session->getTotpRecoveryProof();
            $purpose = $action === 'regenerate' ? TotpMutationPurpose::Regenerate : TotpMutationPurpose::Replace;
            if ($proof === null || !$proof->permits($userId, $binding, $purpose, time())) {
                if (in_array($action, ['regenerate', 'start', 'confirm'], true)
                    && str_contains($this->request->getHeader('Accept'), 'text/html')
                ) {
                    return $this->restartManagement();
                }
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
                if ($action === 'regenerate' || $action === 'confirm') {
                    return $this->retryManagement($session, $action, $proof);
                }
                return $this->denied();
            }

            $session->setTotpRecoveryProof(null);
            $session->setTotpCandidate(null);
            $this->persistSession($session);

            return ActionResponse::ok('', ['codes' => $codes]);
        } catch (TotpDisableException) {
            return $this->disableError($action === 'disable-user');
        } catch (Throwable) {
            return $action === 'disable' ? $this->disableError(false) : $this->denied();
        }
    }

    private function retryManagement(Session $session, string $action, TotpMutationProof $proof): ActionResponse
    {
        if (!str_contains($this->request->getHeader('Accept'), 'text/html')) {
            return $this->denied();
        }

        $userId = $proof->version->userId;
        if ($this->recoverySets->currentVersion($userId) != $proof->version) {
            $session->setTotpRecoveryProof(null);
            $session->setTotpCandidate(null);
        } elseif ($action === 'confirm' && ($candidate = $session->getTotpCandidate()) !== null
            && $candidate['marker'] === null && $this->candidateIsCurrent($candidate)
            && $proof->permits($userId, $this->binding(), TotpMutationPurpose::Replace, time())
        ) {
            return ActionResponse::error(
                __u('Enter a new code and try again. Wait one minute if attempts are limited.'),
                ['seed' => Base32::encodeUpperUnpadded($this->candidateSeed($candidate))],
            );
        }

        return $this->restartManagement();
    }

    private function restartManagement(): ActionResponse
    {
        return ActionResponse::error(__u('Recovery verification failed'), ['retrySecurity' => true]);
    }

    private function disable(Session $session, int $actorId, string $binding, bool $administrator): ActionResponse
    {
        if ($this->request->analyzeString('confirmDisable') !== 'yes'
            || ($administrator && $session->getUserData()->isAdminApp !== true)
        ) {
            return $this->disableError($administrator);
        }
        $targetId = $actorId;
        $verifiedLogin = null;
        if ($administrator) {
            $targetId = filter_var($this->request->analyzeUnsafeString('targetId'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 65535],
            ]);
            $verifiedLogin = $this->request->analyzeUnsafeString('verifiedLogin');
            if ($targetId === false || $targetId === $actorId || $verifiedLogin === null
                || $verifiedLogin === '' || mb_strlen($verifiedLogin) > 50
            ) {
                return $this->denied();
            }
        }

        $proof = $session->getTotpRecoveryProof();
        $now = time();
        $ticket = $this->request->analyzeUnsafeString('disableTicket');
        // The confirmation belongs to the authenticated session even across routine ID rotation.
        $scope = hash('sha256', serialize([$actorId, $targetId, $verifiedLogin]));
        if ($ticket !== null || !$proof?->permits($actorId, $binding, TotpMutationPurpose::Disable, $now)) {
            if ($ticket === null) {
                return $this->requestDisableCredentials($session, $scope);
            }

            $confirmation = $session->getTotpDisableConfirmation();
            if (!$confirmation?->matches($ticket, $scope, $now)) {
                return $this->disableError($administrator);
            }

            $proof = $this->verifyDisableCredentials($actorId, $binding);
            if ($proof === null) {
                return ActionResponse::error(
                    __u('Verification failed. Check your password and enter a new authenticator code. If attempts are limited, wait before retrying.'),
                    ['disableCredentialsRequired' => true, 'disableTicket' => $ticket],
                );
            }
        }

        $session->setTotpDisableConfirmation(null);
        $peer = $this->request->getServer('REMOTE_ADDR');
        try {
            $this->disableTotp->execute(new DisableTotpCommand(
                $actorId,
                $targetId,
                $verifiedLogin,
                filter_var($peer, FILTER_VALIDATE_IP) === false ? '' : $peer,
                $session->getTotpSessionGeneration(),
                $binding,
                $proof,
            ));
        } catch (TotpDisableException $e) {
            if ($e->getCode() !== TotpDisableException::ACTOR_PROOF_INVALID) {
                throw $e;
            }
            if ($ticket === null) {
                $session->setTotpRecoveryProof(null);
            }

            return $this->requestDisableCredentials($session, $scope);
        }
        if ($administrator) {
            return ActionResponse::ok('', ['authenticatorDisabled' => true]);
        }

        try {
            $session->invalidate();
        } catch (SPException) {
            // The committed generation change also invalidates a surviving session record.
        }
        return ActionResponse::ok('', ['authenticatorDisabled' => true, 'url' => 'index.php?r=login/index']);
    }

    private function requestDisableCredentials(Session $session, string $scope): ActionResponse
    {
        $ticket = bin2hex(random_bytes(32));
        $session->setTotpDisableConfirmation(new TotpDisableConfirmation($ticket, $scope, time() + 300));

        return ActionResponse::error(
            __u('Enter your sysPass or LDAP password and a current authenticator code.'),
            ['disableCredentialsRequired' => true, 'disableTicket' => $ticket],
        );
    }

    private function verifyDisableCredentials(int $actorId, string $binding): ?TotpMutationProof
    {
        $password = $this->router->request()->paramsPost()->get('disablePassword');
        $code = $this->request->analyzeUnsafeString('totpCode');
        if (!is_string($password) || $code === null) {
            return null;
        }

        $verifier = $this->passwordVerification->verify($actorId, $password);
        $primaryAt = time();
        if ($verifier === null || ($version = $this->recovery->verifyAuthenticator($actorId, $code)) === null) {
            return null;
        }

        return new TotpMutationProof(
            $version, $binding, TotpMutationPurpose::PasswordAndAuthenticator,
            $primaryAt, time(), TotpMutationProof::credentialRevision($verifier),
        );
    }

    private function disableError(bool $administrator): ActionResponse
    {
        return ActionResponse::error(
            __u('The authenticator could not be disabled. Check its status and confirm the action again.'),
            $administrator ? null : ['retrySecurity' => true],
        );
    }

    private function administratorRecovery(int $actorId, ?string $actorSessionGeneration, bool $reset): ActionResponse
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
        $ip = filter_var($peer, FILTER_VALIDATE_IP) === false ? '' : $peer;
        if (!$reset) {
            $this->administratorRevocation->execute(new RevokeTotpCodesByAdministratorCommand(
                $actorId, $targetId, $login, $ip, $actorSessionGeneration,
            ));

            return ActionResponse::ok('', ['codesRevoked' => true]);
        }

        $this->administratorReset->execute(new ResetTotpByAdministratorCommand(
            $actorId,
            $targetId,
            $login,
            $ip,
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
        $purpose = TotpMutationPurpose::Regenerate;
        $credentialRevision = null;
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey, callable $loadUser, ?UserDto $user = null
        ) use ($pending, $usingRecoveryCode, &$version, &$primaryAt, &$factorAt, &$purpose, &$credentialRevision, $cookie): LoginResponseDto {
            $primaryAt = time();
            $credentialRevision = TotpMutationProof::credentialRevision($user?->pass);
            $purpose = match (true) {
                $usingRecoveryCode => TotpMutationPurpose::Recovery,
                $provider === AuthType::Browser || $credentialRevision === null => TotpMutationPurpose::Regenerate,
                default => TotpMutationPurpose::PasswordAndAuthenticator,
            };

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
            $purpose,
            $primaryAt, $factorAt, $credentialRevision,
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
                    $usingRecoveryCode ? TotpMutationPurpose::Recovery : TotpMutationPurpose::PasswordAndAuthenticator,
                    $claim['issued'], $factorAt, TotpMutationProof::credentialRevision($user->pass),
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
        if (!$this->candidateIsCurrent($candidate)) {
            throw SPException::error(__u('Recovery verification failed'));
        }

        return $this->crypt->decrypt($candidate['payload'], $candidate['key'], $this->keys->get());
    }

    /** @param array{binding:string, createdAt:int} $candidate */
    private function candidateIsCurrent(#[\SensitiveParameter] array $candidate): bool
    {
        $now = time();

        return $candidate['createdAt'] <= $now && $candidate['createdAt'] > $now - 300
            && hash_equals($candidate['binding'], $this->binding());
    }

    /** @return list<string>|null */
    private function confirmReplacement(Session $session, int $userId, string $binding, TotpMutationProof $proof): ?array
    {
        $candidate = $session->getTotpCandidate();
        if ($candidate === null || $candidate['marker'] !== null || !$this->candidateIsCurrent($candidate)) {
            return null;
        }

        return $this->recovery->replace(
            $userId, $binding, $proof, $this->candidateSeed($candidate),
            $this->request->analyzeUnsafeString('totpCode') ?? '',
        );
    }

    private function validPost(#[\SensitiveParameter] ?string $token, bool $formToken = false): bool
    {
        $header = $this->request->getHeader('X-CSRF');
        $form = $this->request->analyzeString('csrf') ?? '';

        return $this->request->getMethod() === Method::POST
            && session_status() === PHP_SESSION_ACTIVE
            && $token !== null
            && hash_equals($token, $formToken ? ($form ?: $header) : ($header ?: $form));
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
