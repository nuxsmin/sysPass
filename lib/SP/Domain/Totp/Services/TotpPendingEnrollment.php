<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Services;

use SP\Domain\Totp\Dtos\TotpCandidateFlow;
use SP\Domain\Totp\Ports\TotpPendingEnrollmentResolver;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;

final readonly class TotpPendingEnrollment implements TotpPendingEnrollmentResolver
{
    public function __construct(
        private TotpRecoveryService $recovery,
        private TotpPolicyRepository $policy,
    ) {
    }

    public function resolve(int $userId): ?array
    {
        $marker = $this->recovery->resetMarker($userId);
        if ($marker !== null) {
            return ['flow' => TotpCandidateFlow::Reset, 'marker' => $marker];
        }

        return $this->policy->isMandatory() && !$this->recovery->hasEnrollment($userId)
            ? ['flow' => TotpCandidateFlow::Mandatory, 'marker' => null]
            : null;
    }
}
