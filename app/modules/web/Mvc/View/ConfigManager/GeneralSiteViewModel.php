<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class GeneralSiteViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $langs
     * @param list<array{id: int|string, name: string, selected: bool}> $themes
     */
    public function __construct(
        public bool $curlAvailable,
        public array $langs,
        public array $themes,
        public string $themeLabel,
        public string $themeMode,
        public int $timeout,
        public string $applicationUrl,
        public bool $https,
        public bool $debug,
        public bool $maintenance,
        public bool $updates,
        public bool $notices,
        public bool $encryptSession,
        public string $encryptLabel,
    ) {
    }
}
