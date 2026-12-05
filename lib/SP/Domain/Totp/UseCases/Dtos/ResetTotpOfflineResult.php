<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases\Dtos;

use SP\Domain\Common\Dtos\Result;

final readonly class ResetTotpOfflineResult implements Result
{
    public function __construct(public string $operationId)
    {
    }
}
