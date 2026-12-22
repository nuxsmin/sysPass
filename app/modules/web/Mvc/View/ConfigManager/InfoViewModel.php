<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class InfoViewModel
{
    public function __construct(
        public string $versionText,
        public string $locale,
        public Html $backAction,
    ) {
    }
}
