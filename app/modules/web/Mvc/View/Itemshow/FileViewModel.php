<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class FileViewModel
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $isImage,
        public string $data,
    ) {
    }
}
