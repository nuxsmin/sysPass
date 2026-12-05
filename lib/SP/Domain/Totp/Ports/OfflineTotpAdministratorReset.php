<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\Models\OfflineTotpResetCase;

interface OfflineTotpAdministratorReset
{
    public function inspectOfflineReset(int $targetId): ?OfflineTotpResetCase;

    public function resetLastAdministrator(OfflineTotpResetCase $case, ?int $uid, ?string $userNamespace): bool;

    public function offlineResetWasCommitted(int $targetId, string $operationId): bool;
}
