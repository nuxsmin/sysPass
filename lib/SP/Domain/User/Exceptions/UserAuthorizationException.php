<?php
/*
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Domain\User\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

final class UserAuthorizationException extends SPException
{
    public const DENIED = 2001;

    public static function denied(): self
    {
        return new self('You don\'t have permission to do this operation', self::ERROR, null, self::DENIED);
    }
}
