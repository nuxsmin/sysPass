<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Install;

use Latte\Runtime\Html;

final readonly class IndexViewModel
{
    /** @param list<array{id: string, name: string, selected: bool}> $languages */
    public function __construct(
        public string $version,
        public Html $errorList,
        public array $languages,
        public string $playIcon,
    ) {
    }
}
