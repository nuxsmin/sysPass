<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

/** Recovery persistence. Callers verify credentials and enforce attempt limits. */
interface TotpRecoveryRepository
{
    /** Capture the generation after primary authentication and before verifying the existing factor. */
    public function currentVersion(int $userId): ?TotpRecoveryVersion;

    /** Consume exactly one code in the captured generation. Success means the delete committed. */
    public function consume(TotpRecoveryVersion $expected, #[\SensitiveParameter] string $code): bool;

    /**
     * Replace the set using proof from the authenticated session. The actor
     * and session binding must come from trusted server-side context.
     * Return plaintext only after commit, or null if proof is denied.
     *
     * @return list<string>|null
     */
    public function regenerate(int $userId, string $sessionBinding, TotpMutationProof $proof): ?array;

    /**
     * Commit a confirmed, active replacement and revoke the previous set.
     * The caller verifies possession of the replacement before confirming it.
     * The actor and session binding come from trusted server-side context.
     */
    public function replace(
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] TotpEnrollment $replacement
    ): bool;
}
