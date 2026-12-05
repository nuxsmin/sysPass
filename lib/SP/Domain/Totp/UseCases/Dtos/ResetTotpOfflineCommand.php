<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases\Dtos;

use SP\Domain\Common\Dtos\Command;
use SP\Domain\Totp\Models\OfflineTotpResetCase;

final readonly class ResetTotpOfflineCommand implements Command
{
    public function __construct(public OfflineTotpResetCase $case, public ?int $uid, public ?string $userNamespace)
    {
    }
}
