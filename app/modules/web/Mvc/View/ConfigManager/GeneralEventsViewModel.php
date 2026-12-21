<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

final readonly class GeneralEventsViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $logEvents
     */
    public function __construct(
        public bool $log,
        public array $logEvents,
        public bool $syslog,
        public bool $remote,
        public string $syslogLabel,
        public string $remoteLabel,
        public string $server,
        public int $port,
    ) {
    }
}
