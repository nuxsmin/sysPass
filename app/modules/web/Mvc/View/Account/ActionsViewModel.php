<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class ActionsViewModel
{
    /**
     * @param list<array{id: int, name: string, title: string, classes: string, buttonClass: string,
     *     icon: string, iconClass: string, data: array<string, string>, type: string, form: string}> $buttons
     * @param list<array{id: int, name: string, title: string, classes: string, buttonClass: string,
     *     icon: string, iconClass: string, data: array<string, string>, type: string, form: string}> $menu
     */
    public function __construct(
        public array $buttons,
        public array $menu,
    ) {
    }
}
