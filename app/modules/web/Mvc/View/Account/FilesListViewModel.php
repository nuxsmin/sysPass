<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

final readonly class FilesListViewModel
{
    /**
     * @param list<array{id: int, name: string, extension: string, thumb: ?string, size: string}> $files
     */
    public function __construct(
        public array $files,
        public string $fileViewRoute,
        public string $fileDownloadRoute,
        public string $fileDeleteRoute,
        public bool $deleteEnabled,
        public string $viewClass,
        public string $viewIcon,
        public string $downloadClass,
        public string $downloadIcon,
        public string $deleteClass,
        public string $deleteIcon,
    ) {
    }
}
