<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class RequestViewModel
{
    public function __construct(
        public string $formRoute,
        public int $accountId,
        public string $name,
        public string $clientName,
        public string $backClassButton,
        public string $backIcon,
        public string $saveClassButton,
        public string $saveIcon,
    ) {
    }
}
