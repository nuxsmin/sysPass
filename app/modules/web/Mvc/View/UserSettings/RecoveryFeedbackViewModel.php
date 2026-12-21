<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\UserSettings;

use Latte\Runtime\Html;

final readonly class RecoveryFeedbackViewModel
{
    public function __construct(
        public bool $showActions,
        public bool $enrollment,
        public bool $activation,
        public ?Html $codes,
    ) {
    }
}
