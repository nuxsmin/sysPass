<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Plugin;

final readonly class PluginViewModel
{
    /**
     * @param list<string> $events
     */
    public function __construct(
        public string $header,
        public string $name,
        public bool $hasInfo,
        public string $version,
        public string $compatibleVersion,
        public string $author,
        public array $events,
    ) {
    }
}
