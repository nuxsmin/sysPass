<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class AccountsViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $mimeTypes
     */
    public function __construct(
        public bool $showAccounts,
        public bool $gdIsAvailable,
        public ?Html $wiki,
        public array $mimeTypes,
        public string $resultsAsCardsLabel,
        public string $secondaryGroupsAccessLabel,
        public string $publicLinksLabel,
        public string $enablePublicLinksLabel,
        public int $accountCount,
        public bool $isAccountLink,
        public bool $isGlobalSearch,
        public bool $isAccountPassToImage,
        public bool $isResultsAsCards,
        public bool $isAccountFullGroupAccess,
        public bool $isAccountExpireEnabled,
        public float $accountExpireTimeDays,
        public bool $isPublinksEnabled,
        public bool $isPublinksImageEnabled,
        public float $publinksMaxTimeMinutes,
        public int $publinksMaxViews,
        public bool $isFilesEnabled,
        public int $filesAllowedSize,
        public Html $backAction,
    ) {
    }
}
