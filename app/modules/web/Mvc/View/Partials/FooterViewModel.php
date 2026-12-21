<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Partials;

final readonly class FooterViewModel
{
    public function __construct(
        public bool $showSession,
        public string $userName,
        public string $userGroup,
        public ?string $userIcon,
        public ?string $userTitle,
        public bool $httpsEnabled,
        public bool $warnOnHttp,
        public bool $debug,
        public bool $isDemo,
        public string $website,
        public string $appName,
        public string $appVersion,
    ) {
    }
}
