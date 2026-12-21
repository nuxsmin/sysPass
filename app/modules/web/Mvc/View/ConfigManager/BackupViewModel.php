<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class BackupViewModel
{
    public function __construct(
        public bool $pharIsAvailable,
        public bool $hasBackup,
        public string $lastBackupTime,
        public ?string $downloadBackupDb,
        public ?string $downloadBackupApp,
        public bool $hasExport,
        public string $lastExportTime,
        public ?string $downloadExport,
        public string $siteName,
        public string $exportAccountsLabel,
        public string $exportPasswordLabel,
        public string $exportPasswordRepeatLabel,
        public Html $backAction,
    ) {
    }
}
