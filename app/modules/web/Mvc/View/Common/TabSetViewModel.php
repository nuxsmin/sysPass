<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Common;

use Latte\Runtime\Html;

final readonly class TabSetViewModel
{
    /**
     * @param array<int, array{title: string, active: bool, content: Html|string}> $tabs
     */
    public function __construct(
        public string $id,
        public string $className,
        public string $label,
        public string $route,
        public bool $grid,
        public array $tabs,
        public bool $settingsView = false,
    ) {
    }
}
