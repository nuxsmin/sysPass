<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class ItemPresetPermissionViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $usersView
     * @param list<array{id: int|string, name: string, selected: bool}> $usersEdit
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroupsView
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroupsEdit
     */
    public function __construct(
        public array $usersView,
        public array $usersEdit,
        public array $userGroupsView,
        public array $userGroupsEdit,
        public string $viewIcon,
        public string $editIcon,
    ) {
    }
}
