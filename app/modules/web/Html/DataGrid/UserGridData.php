<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Html\DataGrid;

final class UserGridData extends DataGridDataBase
{
    /** @param array<int, string> $totpStatus */
    public function __construct(
        public readonly array $totpStatus,
        public readonly ?string $totpCsrf,
        public readonly ?int $actorId,
    ) {
    }
}
