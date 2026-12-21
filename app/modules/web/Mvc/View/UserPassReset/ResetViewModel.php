<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\UserPassReset;

use Latte\Runtime\Html;

final readonly class ResetViewModel
{
    public function __construct(
        public Html $brand,
        public string $hash,
    ) {
    }
}
