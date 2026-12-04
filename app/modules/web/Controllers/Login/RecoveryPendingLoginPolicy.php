<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;

final readonly class RecoveryPendingLoginPolicy implements PendingLoginPolicy
{
    public function __construct(
        private TotpRecoveryService $recovery,
        private bool $enabled,
        private TotpPolicyRepository $policy,
    ) {
    }

    public function requiredStep(int $userId, AuthType $provider, callable $inspectWithKey): ?PendingLoginStep
    {
        if ($this->recovery->resetMarker($userId) !== null) {
            return PendingLoginStep::Enrollment;
        }
        if (!$this->enabled) {
            return null;
        }

        $mandatory = $this->policy->isMandatory();
        if ($this->recovery->hasEnrollment($userId)) {
            if ($mandatory) {
                return PendingLoginStep::Challenge;
            }

            return $inspectWithKey(fn(): bool => $this->recovery->hasActiveEnrollment($userId))
                ? PendingLoginStep::Challenge
                : null;
        }

        return $mandatory ? PendingLoginStep::Enrollment : null;
    }
}
