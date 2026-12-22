<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class FilesViewModel
{
    public function __construct(
        public string $fileListRoute,
        public int $accountId,
        public string $accountIsHistory,
        public int $showDelete,
        public bool $upload,
        public string $filesAllowedExts,
        public string $fileUploadRoute,
        public string $sizeHint,
    ) {
    }
}
