<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class WikiViewModel
{
    public function __construct(
        public bool $enabled,
        public string $searchUrl,
        public string $pageUrl,
        public string $filter,
    ) {
    }
}
