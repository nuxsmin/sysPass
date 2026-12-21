<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Login;

use Latte\Runtime\Html;

final readonly class RecoveryViewModel
{
    public function __construct(
        public Html $brand,
        public string $route,
        public bool $challenge,
        public bool $recovery,
        public bool $enrollment,
        public bool $hasActions,
        public ?string $error,
        public ?Html $codes,
        public ?string $qr,
        public ?string $csrf,
        public ?string $action,
        public ?Html $credentials,
    ) {
    }
}
