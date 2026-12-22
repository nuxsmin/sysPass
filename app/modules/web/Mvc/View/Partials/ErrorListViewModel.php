<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Partials;

final readonly class ErrorListViewModel
{
    /**
     * @param list<array{kind: string, icon: string, class: string, description: string, hint: string}> $errors
     */
    public function __construct(
        public array $errors,
    ) {
    }
}
