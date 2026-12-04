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

final class TotpEnrollException extends SPException
{
    public const DENIED = 71410;
    public const INVALID_CODE = 71411;

    public static function denied(): self
    {
        return self::error('Authenticator setup unavailable', null, self::DENIED);
    }

    public static function invalidCode(): self
    {
        return self::error('Enter a new code and try again. Wait one minute if attempts are limited.', null, self::INVALID_CODE);
    }
}
