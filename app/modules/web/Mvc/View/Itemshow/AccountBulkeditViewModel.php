<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class AccountBulkeditViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroups
     * @param list<array{id: int|string, name: string, selected: bool}> $categories
     * @param list<array{id: int|string, name: string, selected: bool}> $clients
     * @param list<array{id: int|string, name: string, selected: bool}> $tags
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public string $itemsId,
        public array $users,
        public array $userGroups,
        public array $categories,
        public array $clients,
        public array $tags,
        public string $viewIcon,
        public string $editIcon,
        public array $save,
    ) {
    }
}
