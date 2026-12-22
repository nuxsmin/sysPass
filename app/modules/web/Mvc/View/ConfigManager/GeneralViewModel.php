<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class GeneralViewModel
{
    public function __construct(
        public Html $site,
        public Html $events,
        public Html $proxy,
        public Html $auth,
    ) {
    }
}
