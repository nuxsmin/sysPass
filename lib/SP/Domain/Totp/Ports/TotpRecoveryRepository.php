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

use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

/** Persistence for recovery codes. Callers enforce authentication policy, proof freshness and attempt limits. */
interface TotpRecoveryRepository
{
    /** Capture the generation after primary authentication and before verifying the existing factor. */
    public function currentVersion(int $userId): ?TotpRecoveryVersion;

    /** Consume exactly one code in the captured generation. Success means the delete committed. */
    public function consume(TotpRecoveryVersion $expected, #[\SensitiveParameter] string $code): bool;

    /**
     * Replace the captured set. Return plaintext only after commit, or null if the version no longer applies.
     *
     * @return list<string>|null
     */
    public function regenerate(TotpRecoveryVersion $expected): ?array;
}
