<?php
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

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View;

use SP\Domain\Core\Exceptions\FileNotFoundException;
use SP\Domain\Core\UI\ThemeInterface;

use function SP\__;

/**
 * Class TemplateResolver
 */
final readonly class TemplateResolver implements TemplateResolverInterface
{
    public function __construct(private ThemeInterface $theme)
    {
    }

    /**
     * @throws FileNotFoundException
     */
    public function getTemplateFor(string $base, string $name): string
    {
        $extension = match ($base) {
            'configManager' => in_array($name, [
                'general', 'general-site', 'general-events', 'general-proxy', 'general-auth',
                'mail', 'wiki', 'info', 'back-action',
            ], true) ? '.latte' : '.inc',
            'grid', 'eventlog', 'notification', 'plugin' => '.latte',
            'login', 'userPassReset', 'usersettings' => '.latte',
            '_layouts', 'error', 'main', 'common' => '.latte',
            '_partials' => '.latte',
            'itemshow' => '.latte',
            'account' => '.latte',
            'wiki' => '.latte',
            'install', 'upgrade' => '.latte',
            default => '.inc',
        };
        $template = implode(
            DIRECTORY_SEPARATOR,
            [$this->theme->getViewsPath(), $base, $name . $extension]
        );

        if (!is_readable($template)) {
            $msg = sprintf(__('Unable to retrieve "%s" template: %s'), $template, $name);

            throw FileNotFoundException::warning($msg);
        }

        return $template;
    }
}
