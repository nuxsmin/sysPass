<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;

final readonly class SearchSearchboxViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $clients
     * @param list<array{id: int|string, name: string, selected: bool}> $categories
     * @param list<array{id: int|string, name: string, selected: bool}> $tags
     */
    public function __construct(
        public string $searchRoute,
        public string $searchTxt,
        public Html $help,
        public array $clients,
        public array $categories,
        public array $tags,
        public string $createRoute,
        public bool $showGlobalSearch,
        public bool $searchGlobal,
        public bool $favorites,
        public bool $hasSelectedTags,
        public bool $showTags,
        public string $clearIcon,
        public int $count,
        public int $start,
        public int $sortKey,
        public int $sortOrder,
    ) {
    }
}
