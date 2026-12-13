<?php

declare(strict_types=1);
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
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Domain\ItemPreset\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

final class ItemPresetException extends SPException
{
    public const INVALID_TIMEOUT = 71701;
    public const PRESET_CHANGED = 71702;

    public static function invalidTimeout(): self
    {
        return self::error('Timeout must be a whole number between 0 and 604800', null, self::INVALID_TIMEOUT);
    }

    public static function presetChanged(): self
    {
        return self::error('The preset changed. Reopen it and try again.', null, self::PRESET_CHANGED);
    }
}
