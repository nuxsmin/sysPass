<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use Latte\Runtime\Html;

final readonly class UserGroupViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     * @param list<string> $usedBy
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public bool $isView,
        public string $name,
        public string $description,
        public array $users,
        public ?Html $customFields,
        public array $usedBy,
        public bool $hasListedUser,
        public array $save,
    ) {
    }
}
