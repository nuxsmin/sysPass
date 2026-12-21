<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Main;

final readonly class UpdateViewModel
{
    public function __construct(
        public int $numNotices,
        public string $noticesTitle,
        public bool $hasUpdates,
        public string $url,
        public string $title,
        public string $description,
        public ?bool $updateStatus,
    ) {
    }
}
