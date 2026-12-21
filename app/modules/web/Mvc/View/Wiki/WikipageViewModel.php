<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Wiki;

final readonly class WikipageViewModel
{
    /**
     * @param list<array{id: string, url: string}> $results
     * @param array{name: string, url: string, date: string, author: string}|null $info
     */
    public function __construct(
        public string $heading,
        public string $content,
        public string $query,
        public array $results,
        public ?array $info,
    ) {
    }
}
