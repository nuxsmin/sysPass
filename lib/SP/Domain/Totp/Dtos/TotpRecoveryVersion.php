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

namespace SP\Domain\Totp\Dtos;

use InvalidArgumentException;

/** Non-secret version of a User's confirmed enrollment and recovery-code set. */
final readonly class TotpRecoveryVersion
{
    public function __construct(
        public int $userId,
        public string $enrollmentGeneration,
        public string $setGeneration
    ) {
        if ($userId < 1 || $userId > 65535
            || preg_match('/\Ag[A-Za-z0-9_-]{22}\z/', $enrollmentGeneration) !== 1
            || preg_match('/\Ag[A-Za-z0-9_-]{22}\z/', $setGeneration) !== 1) {
            throw new InvalidArgumentException('Invalid TOTP recovery version');
        }
    }

    public static function initial(int $userId): self
    {
        return new self($userId, self::newGeneration(), self::newGeneration());
    }

    public function nextSet(): self
    {
        return new self($this->userId, $this->enrollmentGeneration, self::newGeneration());
    }

    private static function newGeneration(): string
    {
        // A nonnumeric prefix preserves the identifier in SQL dumps.
        return 'g' . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
}
