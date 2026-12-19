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
use SP\Domain\Totp\Dtos\TotpCandidate;
use SP\Domain\Totp\Dtos\TotpCandidateFlow;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpPendingEnrollmentResolver;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryEligibility;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\UseCases\ActivateTotpUseCase;
use SP\Domain\Totp\UseCases\ConfirmMandatoryTotpEnrollmentUseCase;
use SP\Domain\Totp\UseCases\DisableTotpUseCase;
use SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\ConfirmMandatoryTotpEnrollmentCommand;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\RequireTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\EnrollTotpUseCase;
use SP\Domain\Totp\UseCases\RequireTotpByAdministratorUseCase;
use SP\Domain\Totp\UseCases\ResetTotpByAdministratorUseCase;
use SP\Domain\Totp\UseCases\Dtos\RevokeTotpCodesByAdministratorCommand;
use SP\Domain\Totp\UseCases\RevokeTotpCodesByAdministratorUseCase;
use SP\Domain\User\Dtos\UserDto;
use SP\Modules\Web\Controllers\PeerAddress;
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
        private TotpRecoveryEligibility $recoveryEligibility,
        private EnrollTotpUseCase $enrollTotp,
        private RequireTotpByAdministratorUseCase $administratorRequire,
        private ActivateTotpUseCase $activateTotp,
        private ConfirmMandatoryTotpEnrollmentUseCase $confirmMandatoryEnrollment,
        private TotpPendingEnrollmentResolver $pendingEnrollment,
        private TotpPolicyRepository $totpPolicy,
        private ?LocalTotpChallenge $localChallenge = null,
        private bool $selfEnrollmentEnabled = true,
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
        $inlineReplacement = in_array($action, ['start', 'confirm'], true)
            && $this->request->analyzeString('inlineReplacement') === '1';
        try {
            $enroll = in_array($action, ['enroll-start', 'enroll-confirm', 'activate'], true);
            if ($enroll) {
                if (!$this->selfEnrollmentEnabled && $action !== 'activate') {
                    return $this->denied();
                }
                if (!$this->validPost($session->getTotpEnrollCsrf(), true)) {
                    return $this->denied();
                }

                $inlineEnrollment = $this->request->analyzeString('inlineEnrollment') === '1';
                return match ($action) {
                    'enroll-start' => $this->startSelfEnrollment($session, $userId, $inlineEnrollment),
                    'enroll-confirm' => $this->confirmSelfEnrollment($session, $userId, $inlineEnrollment),
                    'activate' => $this->activateInactiveEnrollment($session, $userId),
                };
            }
            $administratorAction = in_array($action, ['reset-user', 'revoke-codes', 'disable-user', 'require-user'], true);
            $disable = $action === 'disable' || $action === 'disable-user';
            if (!$this->validPost(
                $session->getTotpRecoveryCsrf(), $administratorAction || $disable || $action === 'regenerate' || $inlineReplacement
            )
                && !($disable && $this->validPost($session->getTotpDisableCsrf(), true))
                && !($action === 'regenerate' && $this->validPost($session->getTotpRegenerateCsrf(), true))
            ) {
                return $action === 'disable' ? $this->disableError(false) : $this->denied();
            }
            if ($disable) {
                return $this->disable($session, $userId, $binding, $action === 'disable-user');
            }
            if ($action === 'regenerate') {
                return $this->regenerate($session, $userId, $binding);
            }
            if ($administratorAction) {
                if ($user->isAdminApp !== true) {
                    return $this->denied();
                }
                if ($action === 'require-user') {
                    return $this->requireEnrollmentByAdministrator($userId, $session->getTotpSessionGeneration());
                }

                return $this->administratorRecovery($userId, $session->getTotpSessionGeneration(), $action === 'reset-user');
            }
            $proof = $session->getTotpRecoveryProof();
            if ($proof === null || !$proof->permits($userId, $binding, TotpMutationPurpose::Replace, time())) {
                if ($inlineReplacement || (in_array($action, ['start', 'confirm'], true)
                    && str_contains($this->request->getHeader('Accept'), 'text/html'))
                ) {
                    return $this->restartManagement();
                }
                return $this->denied();
            }
            if ($action === 'start') {
                return $this->startManagementSetup(
                    $session, TotpCandidateFlow::Replace, $inlineReplacement ? 'replacementCandidate' : null,
                );
            }

            if ($action !== 'confirm') {
                return $this->denied();
            }
            $codes = $this->confirmReplacement($session, $userId, $binding, $proof, $inlineReplacement);
            if ($codes === null) {
                return $this->retryReplacement($session, $proof, $inlineReplacement);
            }

            $session->setTotpRecoveryProof(null);
            $this->completeCodeIssuance($session);

            return ActionResponse::ok('', ['codes' => $codes]);
        } catch (TotpDisableException) {
            return $this->disableError($action === 'disable-user');
        } catch (Throwable) {
            return $action === 'disable' ? $this->disableError(false) : $this->denied();
        }
    }

    private function regenerate(Session $session, int $userId, string $binding): ActionResponse
    {
        if ($this->recovery->resetMarker($userId) !== null || !$this->recovery->hasEnrollment($userId)) {
            return $this->denied();
        }

        $activeEnrollment = $this->recovery->hasActiveEnrollment($userId);
        $proof = $session->getTotpRecoveryProof();
        $ticket = $this->request->analyzeUnsafeString('regenerateTicket');
        $recentProof = $proof?->permits($userId, $binding, TotpMutationPurpose::Regenerate, time()) === true;
        if (!$activeEnrollment && ($ticket !== null || !$recentProof || !$this->totpPolicy->isMandatory())) {
            return $this->denied();
        }
        // The ticket stays with the authenticated session across routine session ID rotation.
        $scope = hash('sha256', serialize(['regenerate', $userId]));
        if ($ticket !== null) {
            if (!$session->getTotpRegenerateConfirmation()?->matches($ticket, $scope, time())) {
                return $this->requestRegenerationCredentials($session, $scope);
            }
            $proof = $this->verifyManagementCredentials($userId, $binding, 'regeneratePassword');
            if ($proof === null) {
                return $this->managementCredentialsError('regenerate', $ticket);
            }
        } elseif (!$recentProof) {
            return $this->requestRegenerationCredentials($session, $scope);
        }

        $session->setTotpRegenerateConfirmation(null);
        try {
            $codes = $this->recovery->regenerate($userId, $binding, $proof);
            $session->setTotpRecoveryProof(null);
            if ($codes === null) {
                return $activeEnrollment ? $this->requestRegenerationCredentials($session, $scope) : $this->denied();
            }
            $this->completeCodeIssuance($session);

            return ActionResponse::ok('', ['codes' => $codes]);
        } catch (Throwable) {
            return ActionResponse::error(
                __u('Regeneration could not be confirmed. Existing codes may no longer work. Select Regenerate recovery codes to try again.'),
                ['regenerationUnconfirmed' => true],
            );
        }
    }

    private function requestRegenerationCredentials(Session $session, string $scope): ActionResponse
    {
        if (str_contains($this->request->getHeader('Accept'), 'text/html')) {
            return $this->restartManagement();
        }

        $ticket = bin2hex(random_bytes(32));
        $session->setTotpRegenerateConfirmation(new TotpDisableConfirmation($ticket, $scope, time() + 300));

        return ActionResponse::error(
            __u('Enter your sysPass or LDAP password and a current authenticator code.'),
            ['regenerateCredentialsRequired' => true, 'regenerateTicket' => $ticket],
        );
    }

    private function retryReplacement(Session $session, TotpMutationProof $proof, bool $inlineReplacement): ActionResponse
    {
        $html = str_contains($this->request->getHeader('Accept'), 'text/html');
        if (!$html && !$inlineReplacement) {
            return $this->denied();
        }

        $userId = $proof->version->userId;
        if ($this->recoverySets->currentVersion($userId) != $proof->version) {
            $session->setTotpRecoveryProof(null);
            $session->setTotpCandidate(null);
            return $this->restartManagement();
        } elseif (($candidate = $this->replacementCandidate($session, $inlineReplacement)) !== null
            && $proof->permits($userId, $this->binding(), TotpMutationPurpose::Replace, time())
        ) {
            return ActionResponse::error(
                __u('Enter a new code and try again. Wait one minute if attempts are limited.'),
                $inlineReplacement ? ['retryConfirmation' => true]
                    : ['seed' => Base32::encodeUpperUnpadded($this->candidateSeed($candidate))],
            );
        }

        if ($inlineReplacement) {
            return ActionResponse::error(
                __u('This authenticator setup is no longer current. Select Replace authenticator and scan the new QR code.'),
                ['restartReplacement' => true],
            );
        }

        return $this->restartManagement();
    }

    private function restartManagement(): ActionResponse
    {
        return ActionResponse::error(__u('Recovery verification failed'), ['retrySecurity' => true]);
    }

    private function startSelfEnrollment(Session $session, int $userId, bool $inline): ActionResponse
    {
        if ($this->recovery->resetMarker($userId) !== null || $this->recovery->hasEnrollment($userId)) {
            return $this->denied();
        }

        $password = $this->router->request()->paramsPost()->get('enrollPassword');
        if (!is_string($password) || $password === '') {
            return ActionResponse::error(__u('Verification failed. Check your password and try again.'));
        }

        $verifier = $this->passwordVerification->verify($userId, $password);
        if ($verifier === null) {
            return ActionResponse::error(__u('Verification failed. Check your password and try again.'));
        }

        return $this->startManagementSetup(
            $session,
            TotpCandidateFlow::SelfEnroll,
            $inline ? 'enrollmentCandidate' : null,
            TotpMutationProof::credentialRevision($verifier),
        );
    }

    private function startManagementSetup(
        Session $session,
        TotpCandidateFlow $flow,
        ?string $inlineCandidateField,
        #[\SensitiveParameter] ?string $credentialRevision = null,
    ): ActionResponse {
        $seed = $this->startCandidate($session, $flow, null, $credentialRevision);
        $candidate = $session->getTotpCandidate();
        $this->persistSession($session);

        $data = ['seed' => $seed];
        if ($flow === TotpCandidateFlow::SelfEnroll) {
            $data['enrollFlow'] = true;
        }
        if ($inlineCandidateField !== null) {
            if ($candidate === null) {
                return $this->denied();
            }
            $data[$inlineCandidateField] = hash('sha256', $candidate->payload);
        }

        return ActionResponse::ok('', $data);
    }

    private function confirmSelfEnrollment(Session $session, int $userId, bool $inline): ActionResponse
    {
        $candidate = $session->getTotpCandidate();
        if ($candidate === null
            || $candidate->flow !== TotpCandidateFlow::SelfEnroll
            || $candidate->marker !== null
            || !$this->candidateIsCurrent($candidate)
            || ($inline && !$this->matchesSetupCandidate($candidate, 'enrollmentCandidate'))
        ) {
            return $inline ? ActionResponse::error(
                __u('This authenticator setup is no longer current. Select Enable authenticator and scan the new QR code.'),
                ['restartSetup' => true],
            ) : $this->denied();
        }

        $seed = $this->candidateSeed($candidate);
        $code = $this->request->analyzeUnsafeString('totpCode') ?? '';

        try {
            $result = $this->enrollTotp->execute(new EnrollTotpCommand(
                actorId: $userId,
                seed: $seed,
                code: $code,
                seedCreatedAt: $candidate->createdAt,
                credentialRevision: $candidate->credentialRevision ?? '',
                actorSessionGeneration: $session->getTotpSessionGeneration(),
                ipAddress: PeerAddress::fromRequest($this->request),
            ));
        } catch (TotpEnrollException $e) {
            if ($e->getCode() === TotpEnrollException::INVALID_CODE) {
                if ($inline) {
                    return ActionResponse::error($e->getMessage(), ['retryConfirmation' => true]);
                }
                if (str_contains($this->request->getHeader('Accept'), 'text/html')) {
                    return ActionResponse::error(
                        $e->getMessage(),
                        ['seed' => Base32::encodeUpperUnpadded($seed), 'enrollFlow' => true],
                    );
                }
            }

            return $this->denied();
        }

        $this->completeCodeIssuance($session);

        return ActionResponse::ok('', ['codes' => $result->codes, 'enrollFlow' => true]);
    }

    private function activateInactiveEnrollment(Session $session, int $userId): ActionResponse
    {
        if ($this->recovery->resetMarker($userId) !== null
            || !$this->recovery->hasEnrollment($userId)
            || $this->recovery->hasActiveEnrollment($userId)
        ) {
            return $this->denied();
        }

        $password = $this->router->request()->paramsPost()->get('enrollPassword');
        $code = $this->request->analyzeUnsafeString('totpCode') ?? '';
        if (!is_string($password) || $password === '' || $code === '') {
            return ActionResponse::error(
                __u('Verification failed. Check your password and enter a new authenticator code. If attempts are limited, wait before retrying.'),
                ['enrollFlow' => true],
            );
        }

        $verifier = $this->passwordVerification->verify($userId, $password);
        $credentialRevision = $verifier === null ? null : TotpMutationProof::credentialRevision($verifier);
        if ($credentialRevision === null) {
            return ActionResponse::error(
                __u('Verification failed. Check your password and enter a new authenticator code. If attempts are limited, wait before retrying.'),
                ['enrollFlow' => true],
            );
        }

        try {
            $result = $this->activateTotp->execute(new ActivateTotpCommand(
                actorId: $userId,
                code: $code,
                credentialRevision: $credentialRevision,
                actorSessionGeneration: $session->getTotpSessionGeneration(),
                ipAddress: PeerAddress::fromRequest($this->request),
            ));
        } catch (TotpEnrollException $e) {
            if ($e->getCode() === TotpEnrollException::INVALID_CODE) {
                return ActionResponse::error(
                    __u('Verification failed. Check your password and enter a new authenticator code. If attempts are limited, wait before retrying.'),
                    ['enrollFlow' => true],
                );
            }

            return $this->denied();
        }

        $this->completeCodeIssuance($session);

        return ActionResponse::ok('', ['codes' => $result->codes, 'enrollFlow' => true]);
    }

    private function completeCodeIssuance(Session $session): void
    {
        $session->clearTotpRecoveryNotice();
        $session->setTotpCandidate(null);
        $this->persistSession($session);
    }

    private function requireEnrollmentByAdministrator(int $actorId, ?string $actorSessionGeneration): ActionResponse
    {
        $target = $this->parseAdministratorTarget($actorId, rejectSelf: true);
        if ($target === null || $this->request->analyzeString('confirmRequire') !== 'yes') {
            return $this->denied();
        }

        $this->administratorRequire->execute(new RequireTotpByAdministratorCommand(
            $actorId,
            $target['targetId'],
            $target['verifiedLogin'],
            PeerAddress::fromRequest($this->request),
            $actorSessionGeneration,
        ));

        return ActionResponse::ok('', ['enrollmentRequired' => true]);
    }

    private function disable(Session $session, int $actorId, string $binding, bool $administrator): ActionResponse
    {
        if (!$this->recoveryEligibility->canStartDisable()
            || $this->request->analyzeString('confirmDisable') !== 'yes'
            || ($administrator && $session->getUserData()->isAdminApp !== true)
        ) {
            return $this->disableError($administrator);
        }
        $targetId = $actorId;
        $verifiedLogin = null;
        if ($administrator) {
            $target = $this->parseAdministratorTarget($actorId, rejectSelf: true);
            if ($target === null) {
                return $this->denied();
            }
            $targetId = $target['targetId'];
            $verifiedLogin = $target['verifiedLogin'];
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

            $proof = $this->verifyManagementCredentials($actorId, $binding, 'disablePassword');
            if ($proof === null) {
                return $this->managementCredentialsError('disable', $ticket);
            }
        }

        $session->setTotpDisableConfirmation(null);
        try {
            $this->disableTotp->execute(new DisableTotpCommand(
                $actorId,
                $targetId,
                $verifiedLogin,
                PeerAddress::fromRequest($this->request),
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

    private function managementCredentialsError(string $action, #[\SensitiveParameter] string $ticket): ActionResponse
    {
        return ActionResponse::error(
            __u('Verification failed. Check your password and enter a new authenticator code. If attempts are limited, wait before retrying.'),
            [$action . 'CredentialsRequired' => true, $action . 'Ticket' => $ticket],
        );
    }

    private function verifyManagementCredentials(int $actorId, string $binding, string $passwordField): ?TotpMutationProof
    {
        $password = $this->router->request()->paramsPost()->get($passwordField);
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
        $target = $this->parseAdministratorTarget($actorId, rejectSelf: false);
        if ($target === null || $this->request->analyzeString('confirmReset') !== 'yes') {
            return $this->denied();
        }

        $ip = PeerAddress::fromRequest($this->request);
        if (!$reset) {
            $this->administratorRevocation->execute(new RevokeTotpCodesByAdministratorCommand(
                $actorId, $target['targetId'], $target['verifiedLogin'], $ip, $actorSessionGeneration,
            ));

            return ActionResponse::ok('', ['codesRevoked' => true]);
        }

        $this->administratorReset->execute(new ResetTotpByAdministratorCommand(
            $actorId,
            $target['targetId'],
            $target['verifiedLogin'],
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
                if (!$this->recoveryEligibility->canVerifyPendingChallenge($id)) {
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
            if ($this->localChallenge === null) {
                return $this->denied();
            }
            $enrollment = $this->pendingEnrollment->resolve($pending->userId);
            if ($enrollment === null) {
                return $this->denied();
            }
            $claim = $this->localChallenge->enrollment($session, $pending, consume: false);
            $this->localChallenge->revalidate($pending, $claim['revision']);
            $this->localChallenge->verifyTemporaryGrant($claim['temporaryGrant']);
            $seed = null;
            $session->stageVault(function () use ($session, $claim, $enrollment, &$seed): void {
                $this->keys->set($claim['key']);
                $seed = $this->startCandidate($session, $enrollment['flow'], $enrollment['marker']);
            });
            $this->persistSession($session);

            return ActionResponse::ok('', ['seed' => $seed, 'factorOnly' => true]);
        }

        $seed = null;
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey
        ) use ($session, $pending, &$seed): LoginResponseDto {
            if ($pending !== $session->getPendingLogin() || $pending->userId !== $userId || $pending->provider !== $provider
            ) {
                throw SPException::error(__u('Recovery verification failed'));
            }
            $enrollment = $this->pendingEnrollment->resolve($userId);
            if ($enrollment === null) {
                throw SPException::error(__u('Recovery verification failed'));
            }

            $session->stageVault(function () use ($session, $loadKey, $enrollment, &$seed): void {
                // A prepared primary credential wrapper is persisted only by completed login.
                $loadKey(static function (): void {});
                $seed = $this->startCandidate($session, $enrollment['flow'], $enrollment['marker']);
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
        if ($candidate === null
            || ($candidate->flow !== TotpCandidateFlow::Reset && $candidate->flow !== TotpCandidateFlow::Mandatory)
            || ($candidate->flow === TotpCandidateFlow::Reset && $candidate->marker === null)
        ) {
            return $this->denied();
        }

        if ($session->getPendingKeyHandle() !== null) {
            return $this->confirmLocalReset($session, $pending, $candidate);
        }

        $cookie = bin2hex(random_bytes(32));
        $codes = null;
        $actorGeneration = $session->getTotpSessionGeneration();
        $policyGeneration = $session->getTotpPolicySessionGeneration();
        $response = $this->login->doLogin(null, function (
            int $userId, AuthType $provider, callable $loadKey, callable $loadUser
        ) use ($pending, $candidate, &$codes, $cookie, $actorGeneration, $policyGeneration): LoginResponseDto {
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
                function () use ($candidate, $userId, $primaryAt, &$codes, &$wrapper, $actorGeneration, $policyGeneration): void {
                    $codes = $this->verifyReset($userId, $candidate, $primaryAt, $wrapper, $actorGeneration, $policyGeneration);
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

    private function confirmLocalReset(Session $session, PendingLogin $pending, #[\SensitiveParameter] TotpCandidate $candidate): ActionResponse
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
        $actorGeneration = $session->getTotpSessionGeneration();
        $policyGeneration = $session->getTotpPolicySessionGeneration();
        $response = $this->sessions->completePending(
            $pending,
            $id,
            $pending->provider,
            fn() => $this->keys->set($claim['key']),
            function () use (&$user): LoginResponseDto {
                return $this->localChallenge->establish($user);
            },
            function () use ($id, $candidate, $claim, $commit, &$codes, $actorGeneration, $policyGeneration): void {
                $codes = $this->verifyReset($id, $candidate, $claim['issued'], $commit, $actorGeneration, $policyGeneration);
            },
            $cookie,
        );
        $this->persistCompletedSession($session, $cookie);
        $this->localChallenge->recordSuccess($id);

        return ActionResponse::ok('', ['url' => $response->getRedirect(), 'codes' => $codes]);
    }

    /**
     * @param (callable(): void)|null $wrapper
     * @return list<string>
     */
    private function verifyReset(
        int $userId,
        #[\SensitiveParameter] TotpCandidate $candidate,
        int $primaryAt,
        ?callable $wrapper,
        ?string $actorGeneration,
        ?string $policyGeneration,
    ): array {
        $seed = $this->candidateSeed($candidate);
        $code = $this->request->analyzeUnsafeString('totpCode') ?? '';
        $ip = PeerAddress::fromRequest($this->request);
        if ($candidate->flow === TotpCandidateFlow::Reset && $candidate->marker !== null) {
            return $this->recovery->confirmReset(
                $userId,
                $candidate->marker,
                $primaryAt,
                $candidate->createdAt,
                $seed,
                $code,
                $wrapper,
                $ip,
            ) ?? throw SPException::error(__u('Recovery verification failed'));
        }
        if ($candidate->flow !== TotpCandidateFlow::Mandatory) {
            throw SPException::error(__u('Recovery verification failed'));
        }

        try {
            return $this->confirmMandatoryEnrollment->execute(new ConfirmMandatoryTotpEnrollmentCommand(
                actorId: $userId,
                seed: $seed,
                code: $code,
                primaryVerifiedAt: $primaryAt,
                seedCreatedAt: $candidate->createdAt,
                ipAddress: $ip,
                actorSessionGeneration: $actorGeneration,
                policySessionGeneration: $policyGeneration,
                commitWrapper: $wrapper === null ? null : $wrapper(...),
            ))->codes;
        } catch (TotpEnrollException) {
            throw SPException::error(__u('Recovery verification failed'));
        }
    }

    private function startCandidate(
        Session $session,
        TotpCandidateFlow $flow,
        ?string $marker,
        #[\SensitiveParameter] ?string $credentialRevision = null,
    ): string {
        $seed = random_bytes(20);
        $password = $this->keys->get();
        $key = $this->crypt->makeSecuredKey($password);
        if (!is_string($key)) {
            throw SPException::error(__u('Unable to prepare enrollment'));
        }
        $session->setTotpCandidate(new TotpCandidate(
            flow: $flow,
            binding: $this->binding(),
            marker: $marker,
            createdAt: time(),
            payload: $this->crypt->encrypt($seed, $key, $password),
            key: $key,
            credentialRevision: $credentialRevision,
        ));

        return Base32::encodeUpperUnpadded($seed);
    }

    private function candidateSeed(#[\SensitiveParameter] TotpCandidate $candidate): string
    {
        if (!$this->candidateIsCurrent($candidate)) {
            throw SPException::error(__u('Recovery verification failed'));
        }

        return $this->crypt->decrypt($candidate->payload, $candidate->key, $this->keys->get());
    }

    private function candidateIsCurrent(#[\SensitiveParameter] TotpCandidate $candidate): bool
    {
        return $candidate->isCurrent($this->binding(), time());
    }

    private function replacementCandidate(Session $session, bool $inlineReplacement): ?TotpCandidate
    {
        $candidate = $session->getTotpCandidate();
        if ($candidate === null
            || $candidate->flow !== TotpCandidateFlow::Replace
            || $candidate->marker !== null
            || !$this->candidateIsCurrent($candidate)
            || ($inlineReplacement && !$this->matchesSetupCandidate($candidate, 'replacementCandidate'))
        ) {
            return null;
        }

        return $candidate;
    }

    private function matchesSetupCandidate(#[\SensitiveParameter] TotpCandidate $candidate, string $field): bool
    {
        return hash_equals(hash('sha256', $candidate->payload), $this->request->analyzeString($field) ?? '');
    }

    /** @return list<string>|null */
    private function confirmReplacement(
        Session $session,
        int $userId,
        string $binding,
        TotpMutationProof $proof,
        bool $inlineReplacement,
    ): ?array {
        $candidate = $this->replacementCandidate($session, $inlineReplacement);
        if ($candidate === null) {
            return null;
        }

        return $this->recovery->replace(
            $userId, $binding, $proof, $this->candidateSeed($candidate),
            $this->request->analyzeUnsafeString('totpCode') ?? '',
        );
    }

    /** @return array{targetId: int, verifiedLogin: string}|null */
    private function parseAdministratorTarget(int $actorId, bool $rejectSelf): ?array
    {
        $targetId = filter_var($this->request->analyzeUnsafeString('targetId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $verifiedLogin = $this->request->analyzeUnsafeString('verifiedLogin');
        if ($targetId === false
            || ($rejectSelf && $targetId === $actorId)
            || $verifiedLogin === null
            || $verifiedLogin === ''
            || mb_strlen($verifiedLogin) > 50
        ) {
            return null;
        }

        return [
            'targetId' => $targetId,
            'verifiedLogin' => $verifiedLogin,
        ];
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
