<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use Latte\Runtime\Html;

final readonly class ClientViewModel
{
    /**
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public string $name,
        public string $description,
        public ?Html $customFields,
        public bool $isGlobal,
        public array $save,
    ) {
    }
}
