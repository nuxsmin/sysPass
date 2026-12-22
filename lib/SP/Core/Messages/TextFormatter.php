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

namespace SP\Core\Messages;

use SP\Domain\Common\Providers\Filter;
use SP\Domain\Core\Messages\FormatterInterface;

use function SP\__;

/**
 * Class TextFormatter
 *
 * @package SP\Core\Messages
 */
final class TextFormatter implements FormatterInterface
{
    /** @param list<string> $storedNameKeys */
    public function __construct(
        private readonly string $delimiter = PHP_EOL,
        private readonly ?string $webNameKey = null,
        private readonly array $storedNameKeys = []
    ) {
    }

    public function formatDetail(array $text, bool $translate = false): string
    {
        return implode(
            $this->delimiter,
            array_map(
                function (array $detail) use ($translate) {
                    [$key, $value] = $detail;
                    if ($key === $this->webNameKey) {
                        // UploadController also escapes quotes, unlike Filter::getString().
                        $quotes = $key === 'File' ? ENT_QUOTES : ENT_NOQUOTES;
                        $value = htmlspecialchars_decode($value, $quotes | ENT_HTML401);
                    } elseif (in_array($key, $this->storedNameKeys, true)) {
                        // Preserve mixed or raw legacy names that the Web filter could not produce.
                        $decoded = htmlspecialchars_decode($value, ENT_NOQUOTES | ENT_HTML401);
                        if (Filter::getString($decoded) === $value) {
                            $value = $decoded;
                        }
                    } elseif ($translate) {
                        $value = __($value);
                    }

                    return sprintf('%s: %s', $translate ? __($key) : $key, $value);
                },
                $text
            )
        );
    }

    public function formatDescription(array $text, bool $translate = false): string
    {
        if ($translate === true) {
            return implode($this->delimiter, array_map(__(...), $text));
        }

        return implode($this->delimiter, $text);
    }
}
