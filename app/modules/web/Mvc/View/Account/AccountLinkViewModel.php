<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class AccountLinkViewModel
{
    /** @param array{name: string, client: string, category: string, url: string, login: string} $fields */
    public function __construct(
        public string $icon,
        public string $title,
        public int $id,
        public array $fields,
        public string $notes,
        public ?string $password,
        public ?string $image,
    ) {
    }
}
