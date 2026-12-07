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

namespace SP\Modules\Web\Html;

use function SP\__;

/** Renders an anchored disclosure from localized plain text and examples. */
final class ContextualHelp
{
    /**
     * @param string|list<string|array{items: list<string>}|array{examples: array<string, string>}> $text
     */
    public static function render(string $id, string $label, string|array $text): string
    {
        $blocks = [];
        foreach ((array)$text as $entry) {
            if (is_string($entry)) {
                $blocks[] = '<p>' . self::escape($entry) . '</p>';
                continue;
            }

            $items = [];
            if (isset($entry['examples'])) {
                foreach ($entry['examples'] as $example => $description) {
                    $items[] = '<li><code>' . self::escape($example) . '</code><br>'
                        . self::escape($description) . '</li>';
                }
            } else {
                foreach ($entry['items'] as $item) {
                    $items[] = '<li><code>' . self::escape($item) . '</code></li>';
                }
            }
            $blocks[] = '<ul>' . implode('', $items) . '</ul>';
        }

        $name = self::escape(__('Help') . ' – ' . $label);
        $id = self::escape($id);

        return '<div class="sp-help">'
            . '<button type="button" class="sp-help__trigger" aria-expanded="false"'
            . ' aria-controls="' . $id . '" aria-label="' . $name . '" data-help-trigger>'
            . '<i class="material-icons" aria-hidden="true">help_outline</i></button>'
            . '<div id="' . $id . '" class="sp-help__popover" popover="manual" data-help-popover hidden>'
            . implode('', $blocks) . '</div></div>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
