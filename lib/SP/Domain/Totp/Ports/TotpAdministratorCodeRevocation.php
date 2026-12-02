<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

interface TotpAdministratorCodeRevocation
{
    public function revokeByAdministrator(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
    ): bool;
}
