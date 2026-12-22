<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class EncryptionViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroups
     */
    public function __construct(
        public ?string $lastUpdate,
        public ?string $created,
        public ?string $expires,
        public ?int $attempts,
        public int $limit,
        public string $status,
        public string $tone,
        public string $statusIcon,
        public bool $mailEnabled,
        public array $userGroups,
        public string $masterPasswordLabel,
        public string $temporaryPasswordLabel,
        public Html $backAction,
    ) {
    }
}
