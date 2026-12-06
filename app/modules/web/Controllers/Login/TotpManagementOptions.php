<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use Throwable;

use function SP\__u;

final readonly class TotpManagementOptions
{
    public function __construct(
        private bool $enabled,
        private RequestService $request,
        private TotpRecoveryService $recovery,
        private TotpPolicyRepository $totpPolicy,
        private bool $selfEnrollmentEnabled = true,
    ) {
    }

    public function read(Session $session): ActionResponse
    {
        $user = $session->getUserData();
        $userId = $user->id;
        if (!$this->enabled || !$session->isLoggedIn() || !$session->getAuthCompleted() || $userId === null
            || $this->request->getMethod() !== Method::GET
        ) {
            return $this->denied();
        }
        if ($this->request->isHttps() !== true) {
            return ActionResponse::error(__u('HTTPS is required for authenticator recovery'));
        }

        try {
            $actions = [];
            $proof = $session->getTotpRecoveryProof();
            $binding = hash('sha256', session_id());
            $now = time();
            if ($proof?->permits($userId, $binding, TotpMutationPurpose::Replace, $now)) {
                array_push($actions, 'start', 'confirm');
            }

            $mandatory = $this->totpPolicy->isMandatory();
            $hasEnrollment = $this->recovery->hasEnrollment($userId);
            $resetPending = $this->recovery->resetMarker($userId) !== null;
            $activeEnrollment = $hasEnrollment && !$resetPending && $this->hasActiveEnrollment($userId);
            $canRegenerate = $activeEnrollment || ($hasEnrollment && !$resetPending && $mandatory
                && $proof?->permits($userId, $binding, TotpMutationPurpose::Regenerate, $now));
            if ($canRegenerate) {
                $actions[] = 'regenerate';
            }
            $canEnroll = $this->selfEnrollmentEnabled && !$hasEnrollment && !$resetPending;
            $canActivate = $hasEnrollment && !$activeEnrollment && !$resetPending;
            $canDisable = $activeEnrollment && !$mandatory;
            if ($canDisable && $proof?->permits($userId, $binding, TotpMutationPurpose::Disable, $now)) {
                $actions[] = 'disable';
            }
            if ($canEnroll) {
                $actions[] = 'enroll-start';
            }
            if ($canActivate) {
                $actions[] = 'activate';
            }

            return ActionResponse::ok('', [
                'actions' => $actions,
                'csrf' => $this->csrf($session),
                'regenerateCsrf' => $canRegenerate ? $session->initializeTotpRegenerateCsrf() : null,
                'disableCsrf' => $canDisable ? $session->initializeTotpDisableCsrf() : null,
                'enrollCsrf' => ($canEnroll || $canActivate) ? $session->initializeTotpEnrollCsrf() : null,
                'hasEnrollment' => $hasEnrollment,
                'activeEnrollment' => $activeEnrollment,
                'canEnroll' => $canEnroll,
                'canActivate' => $canActivate,
                'canDisable' => $canDisable,
                'mandatory' => $mandatory,
                'usedRecoveryCode' => $proof?->usedRecoveryCode() ?? false,
            ]);
        } catch (Throwable) {
            return $this->denied();
        }
    }

    public function administratorCsrf(Session $session): ?string
    {
        return $this->available($session) && $session->getUserData()->isAdminApp === true
            ? $this->csrf($session)
            : null;
    }

    private function hasActiveEnrollment(int $userId): bool
    {
        try {
            return $this->recovery->resetMarker($userId) === null && $this->recovery->hasActiveEnrollment($userId);
        } catch (Throwable) {
            return false;
        }
    }

    private function available(Session $session): bool
    {
        return $this->enabled && $session->isLoggedIn() && $session->getAuthCompleted()
            && $this->request->isHttps() === true;
    }

    private function csrf(Session $session): string
    {
        $token = $session->getTotpRecoveryCsrf();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $session->setTotpRecoveryCsrf($token);
        }

        return $token;
    }

    private function denied(): ActionResponse
    {
        return ActionResponse::error(__u('Recovery verification failed'));
    }
}
