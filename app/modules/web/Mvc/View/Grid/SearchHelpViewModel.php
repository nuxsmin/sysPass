<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Grid;

use function SP\__;

final readonly class SearchHelpViewModel
{
    public string $label;

    public function __construct(public string $id)
    {
        $this->label = ucwords(__('Special parameters'));
    }
}
