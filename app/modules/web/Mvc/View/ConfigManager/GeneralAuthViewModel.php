<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class GeneralAuthViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $groups
     * @param list<array{id: int|string, name: string, selected: bool}> $profiles
     */
    public function __construct(
        public bool $admin,
        public bool $https,
        public bool $enrolled,
        public bool $mandatory,
        public bool $canManagePolicy,
        public bool $basic,
        public bool $sso,
        public string $domain,
        public string $groupLabel,
        public string $profileLabel,
        public array $groups,
        public array $profiles,
        public int $defaultDays,
        public int $maxDays,
    ) {
    }
}
