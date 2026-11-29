<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Domain\Crypt\Ports;

/** Atomically remove expired or exhausted temporary-key material. */
interface TemporaryKeyCleanup
{
    /** Return true only when expired or exhausted material was removed. */
    public function cleanup(): bool;
}
