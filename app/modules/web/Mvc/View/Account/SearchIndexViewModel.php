<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;

final readonly class SearchIndexViewModel
{
    public function __construct(
        public bool $filtered,
        public string $clearIcon,
        public ?Html $header,
        public ?Html $rows,
        public ?Html $pager,
        public bool $topNavbar,
    ) {
    }
}
