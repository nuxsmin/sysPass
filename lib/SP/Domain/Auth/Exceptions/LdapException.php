<?php
declare(strict_types=1);
/**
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

namespace SP\Domain\Auth\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

/**
 * Class LdapException
 *
 * @package SP\Domain\Auth\Providers\Ldap
 */
final class LdapException extends SPException
{
    public const INVALID_ACCOUNT_STATUS = 703;
    public const DIRECTORY_IDENTITY_CHANGED = 704;

    public static function invalidAccountStatus(): self
    {
        return self::error('Invalid LDAP account status', code: self::INVALID_ACCOUNT_STATUS);
    }

    public static function directoryIdentityChanged(): self
    {
        return self::error('LDAP directory identity changed during sign-in', code: self::DIRECTORY_IDENTITY_CHANGED);
    }
}
