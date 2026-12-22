<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View;

use Latte\Runtime\Html;

final readonly class MainViewModel
{
    /**
     * @param list<array{scheme: string, color: string, media: string}> $themeColors
     * @param list<string> $cssLinks
     * @param list<string> $jsLinks
     * @param array<string, mixed> $environment
     * @param list<Html> $content
     */
    public function __construct(
        public string $lang,
        public string $title,
        public string $page,
        public string $themeMode,
        public array $themeColors,
        public string $favicon,
        public string $faviconSvg,
        public string $touchIcon,
        public string $manifest,
        public array $cssLinks,
        public array $jsLinks,
        public bool $loggedIn,
        public bool $suppressScripts,
        public array $environment,
        public bool $fixedMenu,
        public int $upgraded,
        public array $content,
        public Html $footer,
        public ?Html $dialog,
    ) {
    }
}
