<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\UserSettings;

use Latte\Runtime\Html;

final readonly class SecurityViewModel
{
    public function __construct(
        public bool $totpRetry,
        public bool $activeEnrollment,
        public bool $mandatory,
        public bool $usedRecoveryCode,
        public bool $canEnroll,
        public bool $canReplace,
        public ?string $enrollCsrf,
        public ?string $managementCsrf,
        public ?string $disableCsrf,
        public ?string $regenerateCsrf,
        public ?Html $activationFeedback,
        public ?Html $feedback,
    ) {
    }
}
