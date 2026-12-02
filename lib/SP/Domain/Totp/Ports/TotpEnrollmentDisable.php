<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;

interface TotpEnrollmentDisable
{
    /** Atomically remove the active enrollment, revoke sessions and write the audit event. */
    public function disable(DisableTotpCommand $command): bool;
}
