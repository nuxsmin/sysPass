<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Partials;

final readonly class AppearanceOptionsViewModel
{
    public function __construct(
        public ?string $themeMode,
    ) {
    }
}
