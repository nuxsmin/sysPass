<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Upgrade;

final readonly class IndexViewModel
{
    public function __construct(
        public string $warningIcon,
        public string $playIcon,
    ) {
    }
}
