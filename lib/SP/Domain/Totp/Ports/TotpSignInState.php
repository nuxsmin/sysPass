<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

interface TotpSignInState
{
    /**
     * Keep the User and expected enrollment stable through the session write.
     *
     * @template T
     * @param callable(): T $persist
     * @return T
     */
    public function withSignInState(TotpRecoveryVersion $expected, callable $persist): mixed;
}
