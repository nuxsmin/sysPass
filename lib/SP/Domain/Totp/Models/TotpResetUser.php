<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Models;

final readonly class TotpResetUser
{
    public function __construct(
        public int $id,
        public string $login,
        private bool $administrator,
        private bool $disabled
    ) {
    }

    public function isEnabledAdministrator(): bool
    {
        return $this->administrator && !$this->disabled;
    }

    public function mayReset(self $target, string $verifiedLogin): bool
    {
        return $this->isEnabledAdministrator() && $this->id !== $target->id
            && $verifiedLogin !== '' && $target->login === $verifiedLogin;
    }

    public function mayResetOffline(bool $activeEnrollment, bool $codesRevoked, bool $resetPending): bool
    {
        return $this->isEnabledAdministrator() && $activeEnrollment && $codesRevoked && !$resetPending;
    }

    public function mayDisable(self $target, ?string $verifiedLogin): bool
    {
        return !$target->disabled && ($verifiedLogin === null
            ? $this->id === $target->id
            : $this->mayReset($target, $verifiedLogin));
    }

    public function mayRequireEnrollment(self $target, string $verifiedLogin): bool
    {
        return !$target->disabled && $this->mayReset($target, $verifiedLogin);
    }
}
