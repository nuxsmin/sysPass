<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Common;

final readonly class DebugViewModel
{
    public function __construct(
        public string $time,
        public int $memInit,
        public int $memEnd,
    ) {
    }
}
