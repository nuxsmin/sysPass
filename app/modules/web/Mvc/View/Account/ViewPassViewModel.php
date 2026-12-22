<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class ViewPassViewModel
{
    public function __construct(
        public bool $isImage,
        public bool $isLinked,
        public string $header,
        public string $login,
        public string $pass,
        public string $publicLinkIcon,
        public string $clipboardIcon,
    ) {
    }
}
