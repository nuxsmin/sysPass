<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\UserSettings;

use Latte\Runtime\Html;

final readonly class GeneralViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $langs
     * @param list<array{id: int|string, name: string, selected: bool}> $themes
     */
    public function __construct(
        public string $route,
        public array $langs,
        public array $themes,
        public Html $appearanceOptions,
        public int $resultsPerPage,
        public bool $accountLink,
        public bool $sortViews,
        public bool $topNavbar,
        public bool $optionalActions,
        public bool $resultsAsCards,
        public bool $checkNotifications,
        public bool $showAccountSearchFilters,
        public string $backClass,
        public string $backIcon,
        public string $saveClass,
        public string $saveTitle,
        public string $saveIcon,
    ) {
    }
}
