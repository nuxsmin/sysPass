<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class MailViewModel
{
    /**
     * @param list<string> $securityOptions
     * @param list<array{id: int|string, name: string, selected: bool}> $mailEvents
     */
    public function __construct(
        public bool $enabled,
        public bool $requests,
        public string $server,
        public int $port,
        public array $securityOptions,
        public string $security,
        public string $authLabel,
        public bool $auth,
        public string $user,
        public bool $hasPassword,
        public string $sender,
        public string $recipients,
        public array $mailEvents,
    ) {
    }
}
