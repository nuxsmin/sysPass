<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Partials;

use Latte\Runtime\Html;

final readonly class FixedHeaderViewModel
{
    /**
     * @param list<array{id: string, title: string, icon: string, route: string, view: string, reset: int}> $actions
     * @param list<Html> $content
     */
    public function __construct(
        public string $homeRoute,
        public string $wideLogo,
        public string $compactLogo,
        public bool $showMenu,
        public array $actions,
        public bool $showPassIcon,
        public int $userId,
        public string $userName,
        public string $userGroup,
        public ?string $userIcon,
        public ?string $userTitle,
        public string $appName,
        public string $appVersion,
        public bool $httpsEnabled,
        public bool $isDemo,
        public ?Html $recoveryNotice,
        public string $contentPage,
        public array $content,
    ) {
    }
}
