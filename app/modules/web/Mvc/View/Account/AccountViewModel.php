<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;

final readonly class AccountViewModel
{
    /**
     * @param array{name: string, icon: string, class: string} $title
     * @param list<array{id: int|string, name: string, selected: bool}> $clients
     * @param list<array{id: int|string, name: string, selected: bool}> $categories
     * @param list<array{id: int|string, name: string, selected: bool}> $tags
     * @param list<array{id: int|string, name: string, selected: bool}> $historyData
     */
    public function __construct(
        public array $title,
        public string $binder,
        public bool $isCopy,
        public int $copySourceId,
        public int $accountId,
        public string $formRoute,
        public bool $isView,
        public string $passwordSourceName,
        public string $name,
        public string $url,
        public string $login,
        public string $notes,
        public ?int $parentId,
        public ?int $clientId,
        public ?int $categoryId,
        public array $clients,
        public array $categories,
        public array $tags,
        public array $historyData,
        public bool $addClientEnabled,
        public string $addClientRoute,
        public bool $addCategoryEnabled,
        public string $addCategoryRoute,
        public bool $addTagEnabled,
        public string $addTagRoute,
        public string $addIcon,
        public bool $showPass,
        public bool $expireEnabled,
        public string $accountPassDateChange,
        public string $sk,
        public ?string $lastModification,
        public ?string $publicLinkUrl,
        public string $deepLink,
        public string $publicLinkIcon,
        public ?Html $customFields,
        public ?Html $permissions,
        public ?Html $files,
        public ?Html $details,
        public ?Html $linked,
        public Html $actions,
    ) {
    }
}
