<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Services;

use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryEligibility;
use SP\Domain\Totp\Ports\TotpRecoveryService;

final readonly class TotpRecoveryPolicy implements TotpRecoveryEligibility
{
    public function __construct(
        private TotpPolicyRepository $policy,
        private TotpRecoveryService $recovery,
    ) {
    }

    public function canStartDisable(): bool
    {
        return !$this->policy->isMandatory();
    }

    public function canVerifyPendingChallenge(int $userId): bool
    {
        return $this->recovery->resetMarker($userId) === null
            && ($this->policy->isMandatory() || $this->recovery->hasActiveEnrollment($userId));
    }
}
