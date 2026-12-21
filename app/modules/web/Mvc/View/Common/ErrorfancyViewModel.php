<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Common;

use Latte\Runtime\Html;

final readonly class ErrorfancyViewModel
{
    public function __construct(
        public Html $errorList,
    ) {
    }
}
