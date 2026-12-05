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

namespace SP\Domain\Totp\Services;

use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

final class TotpRecoveryCode
{
    private const CODE_COUNT = 10;
    private const CODE_LENGTH = 38;

    public static function slot(#[\SensitiveParameter] string $code): ?int
    {
        if (strlen($code) !== self::CODE_LENGTH || preg_match('/\Av1-([0-9]{2})-[0-9a-f]{32}\z/', $code, $parts) !== 1) {
            return null;
        }

        $slot = (int)$parts[1];

        return $slot >= 1 && $slot <= self::CODE_COUNT ? $slot : null;
    }

    /** @return array<int, string> Codes keyed by their public slot, starting at one. */
    public static function generateSet(): array
    {
        $codes = [];
        for ($slot = 1; $slot <= self::CODE_COUNT; ++$slot) {
            $codes[$slot] = sprintf('v1-%02d-%s', $slot, bin2hex(random_bytes(16)));
        }

        return $codes;
    }

    public static function hashInput(TotpRecoveryVersion $version, #[\SensitiveParameter] string $code): string
    {
        // The longest input is 67 ASCII bytes, within the HashService bcrypt boundary.
        return $version->userId . ':' . $version->setGeneration . $code;
    }
}
