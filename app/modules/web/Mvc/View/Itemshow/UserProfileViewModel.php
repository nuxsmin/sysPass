<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class UserProfileViewModel
{
    /**
     * @param array<string, bool> $permissions
     * @param list<string> $usedBy
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public bool $isView,
        public string $name,
        public array $permissions,
        public array $usedBy,
        public array $save,
    ) {
    }
}
