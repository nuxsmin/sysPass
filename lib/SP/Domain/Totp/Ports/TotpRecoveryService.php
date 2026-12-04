<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

interface TotpRecoveryService
{
    public function resetMarker(int $userId): ?string;

    public function hasEnrollment(int $userId): bool;

    public function hasActiveEnrollment(int $userId): bool;

    public function recover(int $userId, #[\SensitiveParameter] string $code, ?TotpRecoveryVersion $expected = null): ?TotpRecoveryVersion;

    public function verifyAuthenticator(int $userId, #[\SensitiveParameter] string $code, ?TotpRecoveryVersion $expected = null): ?TotpRecoveryVersion;

    /** @return list<string>|null */
    public function regenerate(int $userId, string $binding, TotpMutationProof $proof): ?array;

    /** @return list<string>|null */
    public function replace(
        int $userId,
        string $binding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
    ): ?array;

    /**
     * @param (callable(): void)|null $commitWrapper
     * @return list<string>|null
     */
    public function confirmReset(
        int $userId,
        string $marker,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
        ?callable $commitWrapper = null,
        string $ipAddress = '',
    ): ?array;
}
