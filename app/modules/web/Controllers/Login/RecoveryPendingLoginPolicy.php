<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Totp\Ports\TotpRecoveryService;

final readonly class RecoveryPendingLoginPolicy implements PendingLoginPolicy
{
    public function __construct(private TotpRecoveryService $recovery, private bool $enabled)
    {
    }

    public function requiredStep(int $userId, AuthType $provider, callable $inspectWithKey): ?PendingLoginStep
    {
        if ($this->recovery->resetMarker($userId) !== null) {
            return PendingLoginStep::Enrollment;
        }

        return $this->enabled && $this->recovery->hasEnrollment($userId)
            && $inspectWithKey(fn(): bool => $this->recovery->hasActiveEnrollment($userId))
            ? PendingLoginStep::Challenge
            : null;
    }
}
