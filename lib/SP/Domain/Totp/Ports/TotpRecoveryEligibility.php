<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

interface TotpRecoveryEligibility
{
    public function canStartDisable(): bool;

    public function canVerifyPendingChallenge(int $userId): bool;
}
