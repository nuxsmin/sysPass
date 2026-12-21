<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Notification;

final readonly class NotificationViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     */
    public function __construct(
        public string $header,
        public bool $isView,
        public string $route,
        public string $nextAction,
        public string $type,
        public string $component,
        public string $date,
        public string $description,
        public bool $showAdmin,
        public array $users,
        public bool $sticky,
        public bool $onlyAdmin,
        public bool $checked,
        public string $saveClass,
        public string $saveTitle,
    ) {
    }
}
