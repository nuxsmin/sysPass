<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Auth\Ports;

interface CurrentPasswordVerification
{
    /** Returns the current stored verifier after successful password verification. */
    public function verify(int $actorId, #[\SensitiveParameter] string $password): ?string;
}
