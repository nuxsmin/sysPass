<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class LinkedAccountsViewModel
{
    /**
     * @param list<array{id: int, name: string, clientName: string}> $linkedAccounts
     */
    public function __construct(
        public array $linkedAccounts,
        public string $editClass,
        public string $editIcon,
        public string $viewClass,
        public string $viewIcon,
    ) {
    }
}
