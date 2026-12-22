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

use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Messages\EventMessageFormatterInterface;

/**
 * Composes event messages using the application formatters.
 */
final class EventMessageFormatter implements EventMessageFormatterInterface
{
    public function __construct(private readonly bool $web = false)
    {
    }

    /**
     * @param EventMessage<mixed> $message
     */
    public function composeText(
        EventMessage $message,
        string $delimiter = PHP_EOL,
        ?string $eventlogAction = null
    ): string {
        if ($message->getDescriptionCounter() === 0 && $message->getDetailsCounter() === 0) {
            return '';
        }

        // These Web events supply names with a known layer of HTML escaping.
        // The same event identifier alone does not establish that for API events.
        $nameKey = $this->web ? match ($eventlogAction) {
            'create.tag', 'edit.tag',
            'create.userGroup', 'edit.userGroup',
            'create.userProfile', 'edit.userProfile' => 'Name',
            'create.user', 'edit.user' => 'User',
            'create.customField', 'edit.customField' => 'Field',
            'create.category', 'edit.category' => 'Category',
            'create.client' => 'Client',
            'upload.accountFile', 'download.accountFile', 'show.accountFile' => 'File',
            default => null,
        } : null;
        // These account events read both names from storage, including after a revision restore.
        $storedNameKeys = $this->web
            && in_array($eventlogAction, [
                'create.account',
                'edit.account',
                'edit.account.restore',
                'delete.account',
                'upload.accountFile',
            ], true)
            ? ['Account', 'Client']
            : [];
        $formatter = new TextFormatter($delimiter, $nameKey, $storedNameKeys);

        return implode(
            $delimiter,
            array_filter([
                             $message->getDescription($formatter, true),
                             $message->getDetails($formatter, true)
                         ])
        );
    }

    public function formatDescription(EventMessage $message, bool $translate = false): string
    {
        $formatter = new TextFormatter();

        return $message->getDescription($formatter, $translate);
    }

    /**
     * @param EventMessage<mixed> $message
     */
    public function composeHtml(EventMessage $message): string
    {
        $formatter = new HtmlFormatter();

        $output = '<div class="event-message">';
        $output .= '<div class="event-description">' . $message->getDescription($formatter, true) . '</div>';
        $output .= '<div class="event-details">' . $message->getDetails($formatter, true) . '</div>';
        $output .= '</div>';

        return $output;
    }
}
