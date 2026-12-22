<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Login;

final readonly class RecoveryCredentialsViewModel
{
    public function __construct(
        public bool $primaryRequired,
        public bool $unlockRequired,
    ) {
    }
}
