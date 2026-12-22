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

namespace SP\Modules\Web\Presenters\Helpers;

use SP\Domain\Common\Providers\Html;

/** Returns untrusted text. HTML consumers must escape it after any truncation. */
final class NotificationDescription
{
    public static function text(?string $stored, bool $summary = false): string
    {
        $stored ??= '';
        // Strip generated markup before restoring literal angle brackets entered in the form.
        $text = $summary ? Html::stripTags($stored) : $stored;

        // Raw angle brackets cannot come from Filter::getString(). Preserve legacy event text.
        if (str_contains($stored, '<') || str_contains($stored, '>')) {
            return $text;
        }

        return htmlspecialchars_decode($text, ENT_NOQUOTES);
    }
}
