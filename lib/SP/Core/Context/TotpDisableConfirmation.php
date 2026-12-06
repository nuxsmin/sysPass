<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Core\Context;

final readonly class TotpDisableConfirmation
{
    public function __construct(
        #[\SensitiveParameter] public string $ticket,
        public string $scope,
        public int $expires,
    ) {
    }

    public function matches(#[\SensitiveParameter] string $ticket, string $scope, int $now): bool
    {
        return $this->expires > $now
            && hash_equals($this->ticket, $ticket)
            && hash_equals($this->scope, $scope);
    }
}
