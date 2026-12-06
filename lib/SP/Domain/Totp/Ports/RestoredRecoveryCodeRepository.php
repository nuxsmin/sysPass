<?php
/*
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

/** Offline restore operations. The operator must hold external write exclusion and validate the master key. */
interface RestoredRecoveryCodeRepository
{
    /** Remove every set and verifier in one transaction and verify emptiness before committing. */
    public function revokeRestoredCodes(): void;

    /** Check both tables while the installation remains offline. */
    public function restoredCodesAreRevoked(): bool;
}
