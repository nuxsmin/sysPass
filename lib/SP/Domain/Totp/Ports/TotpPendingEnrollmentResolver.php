<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\Dtos\TotpCandidateFlow;

interface TotpPendingEnrollmentResolver
{
    /** @return array{flow: TotpCandidateFlow, marker: ?string}|null */
    public function resolve(int $userId): ?array;
}
