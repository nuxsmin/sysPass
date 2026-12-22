<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class EditPassViewModel
{
    /**
     * @param array{name: string, icon: string, class: string} $title
     */
    public function __construct(
        public array $title,
        public string $accountName,
        public string $clientName,
        public string $accountUrl,
        public string $accountLogin,
        public bool $isLinkableUrl,
        public string $formRoute,
        public int $accountId,
        public bool $expireEnabled,
        public string $accountPassDateChange,
        public string $backClassButton,
        public string $backIcon,
        public string $saveClassButton,
        public string $saveIcon,
    ) {
    }
}
