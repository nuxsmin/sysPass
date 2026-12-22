<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;

final readonly class SearchPageViewModel
{
    public function __construct(public Html $toolbar, public Html $results)
    {
    }
}
