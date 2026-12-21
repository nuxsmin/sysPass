<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class GeneralProxyViewModel
{
    public function __construct(
        public bool $enabled,
        public string $proxyLabel,
        public string $server,
        public int $port,
        public string $user,
        public bool $hasPassword,
    ) {
    }
}
