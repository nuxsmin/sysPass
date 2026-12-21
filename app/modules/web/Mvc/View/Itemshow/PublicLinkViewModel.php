<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class PublicLinkViewModel
{
    /**
     * @param list<array{id: int|string, selected: bool, label: string}> $accounts
     * @param array<string, string> $details
     * @param list<string>|null $usage
     */
    public function __construct(
        public string $header,
        public bool $isView,
        public string $route,
        public array $accounts,
        public bool $notify,
        public array $details,
        public string $url,
        public ?array $usage,
        public string $saveClass,
        public string $saveTitle,
        public string $saveIcon,
    ) {
    }
}
