<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class PermissionsViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $otherUsersView
     * @param list<array{id: int|string, name: string, selected: bool}> $otherUsersEdit
     * @param list<array{id: int|string, name: string, selected: bool}> $otherUserGroupsView
     * @param list<array{id: int|string, name: string, selected: bool}> $otherUserGroupsEdit
     * @param list<array{id: int|string, name: string, selected: bool}>|null $users
     * @param list<array{id: int|string, name: string, selected: bool}>|null $userGroups
     */
    public function __construct(
        public bool $showPermission,
        public bool $isView,
        public bool $isCopy,
        public array $otherUsersView,
        public array $otherUsersEdit,
        public array $otherUserGroupsView,
        public array $otherUserGroupsEdit,
        public ?array $users,
        public ?array $userGroups,
        public ?bool $privateUser,
        public ?bool $privateGroup,
        public string $viewIcon,
        public string $editIcon,
    ) {
    }
}
