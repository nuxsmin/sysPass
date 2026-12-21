<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class ImportViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroups
     */
    public function __construct(
        public array $users,
        public array $userGroups,
        public string $defaultUserLabel,
        public string $defaultGroupLabel,
        public string $importPasswordLabel,
        public string $masterPasswordLabel,
        public Html $backAction,
    ) {
    }
}
