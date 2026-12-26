<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Dtos;

use SP\Domain\User\Models\ProfileData;

final readonly class WebSessionState
{
    public function __construct(
        public ?string $generation,
        public bool $isAdminApp,
        public bool $isAdminAcc,
        public int $profileId,
        public ProfileData $profile,
    ) {
    }
}
