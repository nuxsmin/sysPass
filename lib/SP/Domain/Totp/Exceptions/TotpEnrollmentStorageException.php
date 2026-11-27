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

namespace SP\Domain\Totp\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

final class TotpEnrollmentStorageException extends SPException
{
    public const INVALID_PAYLOAD = 71401;
    public const ENCRYPTION_FAILED = 71402;
    public const DECRYPTION_FAILED = 71403;
    public const WRITE_FAILED = 71404;
    public const TRANSACTION_REQUIRED = 71405;
    public const NONTRANSACTIONAL_STORAGE = 71406;

    public static function invalidPayload(): self
    {
        return self::error('Invalid TOTP enrollment payload', null, self::INVALID_PAYLOAD);
    }

    public static function encryptionFailed(): self
    {
        return self::error('Unable to encrypt TOTP enrollment', null, self::ENCRYPTION_FAILED);
    }

    public static function decryptionFailed(): self
    {
        return self::error('Unable to decrypt TOTP enrollment', null, self::DECRYPTION_FAILED);
    }

    public static function writeFailed(string $message): self
    {
        return self::error($message, null, self::WRITE_FAILED);
    }

    public static function transactionRequired(): self
    {
        return self::error('TOTP rotation requires the master password transaction', null, self::TRANSACTION_REQUIRED);
    }

    public static function nonTransactionalStorage(): self
    {
        return self::error('TOTP enrollment creation requires InnoDB storage', null, self::NONTRANSACTIONAL_STORAGE);
    }
}
