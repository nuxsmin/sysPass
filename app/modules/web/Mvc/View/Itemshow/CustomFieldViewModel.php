<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class CustomFieldViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $types
     * @param list<array{id: int|string, name: string, selected: bool}> $modules
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public string $name,
        public string $help,
        public bool $required,
        public bool $isEncrypted,
        public array $types,
        public array $modules,
        public array $save,
    ) {
    }
}
