<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Partials;

use Latte\Runtime\Html;

final readonly class ErrorViewModel
{
    public function __construct(
        public bool $accessDeniedPage,
        public bool $skipBackButton,
        public string $backIcon,
        public ?Html $errorList,
    ) {
    }
}
