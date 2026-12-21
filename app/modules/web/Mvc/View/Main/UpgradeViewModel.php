<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Main;

final readonly class UpgradeViewModel
{
    /**
     * @param list<string> $constraints
     * @param array<string, string> $fields
     */
    public function __construct(
        public string $upgradeVersion,
        public string $type,
        public string $version,
        public string $action,
        public array $constraints,
        public array $fields,
        public bool $reencrypt,
        public int $numAccounts,
        public string $taskId,
        public string $warningClass,
        public string $warningIcon,
        public string $playIcon,
    ) {
    }
}
