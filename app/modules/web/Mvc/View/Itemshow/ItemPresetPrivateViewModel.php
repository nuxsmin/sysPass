<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class ItemPresetPrivateViewModel
{
    public function __construct(
        public bool $disabled,
        public bool $privateUser,
        public bool $privateGroup,
    ) {
    }
}
