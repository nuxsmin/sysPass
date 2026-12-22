<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;

final readonly class HistoryViewModel
{
    /**
     * @param array{name: string, icon: string, class: string} $title
     * @param list<array{id: int|string, name: string, selected: bool}> $clients
     * @param list<array{id: int|string, name: string, selected: bool}> $categories
     * @param list<array{id: int|string, name: string, selected: bool}> $historyData
     */
    public function __construct(
        public array $title,
        public int $revisionId,
        public string $historyRevisionLabel,
        public string $formRoute,
        public int $accountId,
        public string $name,
        public string $url,
        public string $login,
        public string $notes,
        public string $dateEdit,
        public string $editor,
        public string $accountPassDateChange,
        public array $clients,
        public array $categories,
        public array $historyData,
        public ?Html $details,
        public Html $actions,
    ) {
    }
}
