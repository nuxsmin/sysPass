<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Error;

use Latte\Runtime\Html;

final readonly class ErrorDatabaseViewModel
{
    public function __construct(
        public Html $errorList,
        public string $backIcon,
        public string $playIcon,
        public bool $showInstall,
    ) {
    }
}
