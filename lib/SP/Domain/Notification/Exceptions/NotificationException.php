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

namespace SP\Domain\Notification\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

/** Notification failures reserve codes 72001–72099. */
final class NotificationException extends SPException
{
    public const NOT_FOUND = 72001;
    public const REMOVAL_FAILED = 72002;

    public static function notFound(): self
    {
        return self::info('Notification not found', null, self::NOT_FOUND);
    }

    public static function removalFailed(): self
    {
        return self::error('Error while deleting the notification', null, self::REMOVAL_FAILED);
    }
}
