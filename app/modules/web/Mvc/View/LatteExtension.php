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

namespace SP\Modules\Web\Mvc\View;

use Latte\Engine;
use Latte\Extension;

use function SP\__;

final class LatteExtension extends Extension
{
    public function __construct(private readonly string $release)
    {
    }

    public function getFunctions(): array
    {
        // Engine::addFunction() only accepts names beginning with a letter.
        return [
            '__' => static function (string $message, string|int|null $value = null): string {
                $text = __($message);
                return $value === null ? $text : strtr($text, ['%s' => (string)$value, '%1$s' => (string)$value]);
            },
        ];
    }

    public function getCacheKey(Engine $engine): string
    {
        // Latte reuses loaded template classes by key, independently of the cache directory.
        return $this->release;
    }
}
