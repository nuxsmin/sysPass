<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Login;

use Latte\Runtime\Html;

final readonly class IndexViewModel
{
    public function __construct(
        public Html $brand,
        public ?string $notice,
        public bool $loggedOut,
        public string $from,
        public string $signature,
        public bool $mailEnabled,
        public bool $updated,
        public bool $isDemo,
    ) {
    }
}
