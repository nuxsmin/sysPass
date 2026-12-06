<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases\Dtos;

use SP\Domain\Common\Dtos\Command;
use SP\Domain\Totp\Dtos\TotpMutationProof;

final readonly class DisableTotpCommand implements Command
{
    public function __construct(
        public int $actorId,
        public int $targetId,
        public ?string $verifiedLogin,
        public string $ipAddress,
        public ?string $actorSessionGeneration,
        public string $sessionBinding,
        public TotpMutationProof $proof,
    ) {
    }
}
