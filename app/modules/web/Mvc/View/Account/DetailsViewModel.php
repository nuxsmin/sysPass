<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class DetailsViewModel
{
    public function __construct(
        public bool $history,
        public int $id,
        public int $views,
        public int $decryptions,
        public string $dateAdd,
        public string $userName,
        public string $userGroupName,
        public ?string $lastModification,
        public bool $modified,
        public string $dateEdit,
        public string $editor,
        public string $accountPassDate,
        public string $accountPassDateChange,
    ) {
    }
}
