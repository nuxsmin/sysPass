<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class AuthTokenViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     * @param list<array{id: int|string, name: string, selected: bool}> $actions
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public bool $isView,
        public bool $disabled,
        public array $users,
        public array $actions,
        public string $expireDateDisplay,
        public string $expireDateValue,
        public string $maxExpireDateValue,
        public string $expireDateInitial,
        public string $expiryLabel,
        public bool $isAdminApp,
        public bool $isNoExpiry,
        public array $save,
    ) {
    }
}
