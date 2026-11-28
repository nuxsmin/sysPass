<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

interface TotpSeedConfirmation
{
    public function matchingStep(
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
        int $now
    ): ?int;
}
