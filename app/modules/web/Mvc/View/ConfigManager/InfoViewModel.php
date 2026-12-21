<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class InfoViewModel
{
    /**
     * @param array<string, string> $dbInfo
     * @param array<string, string>|null $opcache
     */
    public function __construct(
        public string $versionText,
        public string $version,
        public string $configVersion,
        public string $appVersion,
        public string $databaseVersion,
        public array $dbInfo,
        public ?string $statistics,
        public string $dbName,
        public string $phpVersion,
        public string $serverSoftware,
        public int $memory,
        public string $scriptOwner,
        public int $downloadRate,
        public string $extensions,
        public string $missingExtensions,
        public ?array $opcache,
        public string $locale,
        public bool $securedSession,
        public string $configBackupDate,
        public bool $downloadLog,
        public string $backupUrl,
        public string $logName,
        public string $logUrl,
        public string $downloadIcon,
        public Html $backAction,
    ) {
    }
}
