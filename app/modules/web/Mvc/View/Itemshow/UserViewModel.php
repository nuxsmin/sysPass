<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use Latte\Runtime\Html;

final readonly class UserViewModel
{
    /**
     * @param array{class: string, title: string, icon: string} $ldapIcon
     * @param list<array{id: int|string, name: string, selected: bool}> $profiles
     * @param list<array{id: int|string, name: string, selected: bool}> $groups
     * @param list<array{ref: string, icon: string, name: string}>|null $usage
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public bool $isView,
        public bool $isCreate,
        public bool $detailsOnly,
        public bool $readOnly,
        public string $name,
        public string $notes,
        public string $login,
        public bool $ldap,
        public array $ldapIcon,
        public bool $useSso,
        public string $ssoLogin,
        public string $email,
        public array $profiles,
        public array $groups,
        public ?Html $customFields,
        public bool $showRoles,
        public bool $adminApp,
        public bool $adminAcc,
        public bool $mailEnabled,
        public bool $changePass,
        public bool $disabled,
        public string $loginCount,
        public string $lastLogin,
        public string $lastUpdate,
        public string $lastUpdateMPass,
        public ?array $usage,
        public array $save,
    ) {
    }
}
