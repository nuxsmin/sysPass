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

final class TotpPolicyException extends SPException
{
    public const DENIED = 71412;
    public const ACTOR_NOT_ENROLLED = 71413;
    public const MAINTENANCE_ACTIVE = 71414;

    public static function denied(): self
    {
        return self::error('You don\'t have permission to do this operation', null, self::DENIED);
    }

    public static function actorNotEnrolled(): self
    {
        return self::error(
            'Activate or set up your own authenticator before changing the mandatory two-factor authentication policy',
            null,
            self::ACTOR_NOT_ENROLLED
        );
    }

    public static function maintenanceActive(): self
    {
        return self::error(
            'Disable maintenance mode before enabling mandatory two-factor authentication',
            null,
            self::MAINTENANCE_ACTIVE
        );
    }
}
