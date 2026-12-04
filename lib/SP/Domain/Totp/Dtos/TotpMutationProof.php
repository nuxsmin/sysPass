<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);


namespace SP\Domain\Totp\Dtos;

/**
 * Server-only evidence. The driving adapter records each verification time at
 * success and binds the evidence to a digest of the authenticated session ID
 * after completion. Reuse the original verification times across requests.
 */
final readonly class TotpMutationProof
{
    private const LIFETIME_SECONDS = 300;

    public function __construct(
        public TotpRecoveryVersion $version,
        private string $sessionBinding,
        private TotpMutationPurpose $purpose,
        private int $primaryVerifiedAt,
        private int $factorVerifiedAt,
        private ?string $credentialRevision = null,
    ) {
    }

    public function usedRecoveryCode(): bool
    {
        return $this->purpose === TotpMutationPurpose::Recovery;
    }

    public function isPasswordBacked(): bool
    {
        return $this->purpose === TotpMutationPurpose::PasswordAndAuthenticator;
    }

    public function afterSessionRotation(string $oldBinding, string $newBinding, int $now): ?self
    {
        if ($newBinding === '' || !$this->isBoundAndFresh($oldBinding, $now)) {
            return null;
        }

        return new self(
            $this->version,
            $newBinding,
            $this->purpose,
            $this->primaryVerifiedAt,
            $this->factorVerifiedAt,
            $this->credentialRevision ?? null,
        );
    }

    public static function credentialRevision(#[\SensitiveParameter] ?string $verifier): ?string
    {
        return $verifier === null || $verifier === '' ? null : hash('sha256', "totp-disable\0" . $verifier);
    }

    public function matchesCredential(#[\SensitiveParameter] ?string $verifier): bool
    {
        $revision = self::credentialRevision($verifier);

        return $revision !== null && isset($this->credentialRevision)
            && hash_equals($this->credentialRevision, $revision);
    }

    public function permits(
        int $userId,
        string $sessionBinding,
        TotpMutationPurpose $action,
        int $now
    ): bool {
        return $userId === $this->version->userId
            && $this->isBoundAndFresh($sessionBinding, $now)
            && match ($action) {
                TotpMutationPurpose::Regenerate, TotpMutationPurpose::Replace =>
                    $this->purpose === $action || $this->purpose === TotpMutationPurpose::Recovery
                    || ($action === TotpMutationPurpose::Regenerate
                        && $this->purpose === TotpMutationPurpose::PasswordAndAuthenticator),
                TotpMutationPurpose::Disable => $this->purpose === TotpMutationPurpose::PasswordAndAuthenticator
                    && isset($this->credentialRevision),
                TotpMutationPurpose::Recovery, TotpMutationPurpose::PasswordAndAuthenticator => false,
            };
    }

    private function isBoundAndFresh(string $sessionBinding, int $now): bool
    {
        return $sessionBinding !== ''
            && hash_equals($this->sessionBinding, $sessionBinding)
            && $this->isFresh($this->primaryVerifiedAt, $now)
            && $this->isFresh($this->factorVerifiedAt, $now);
    }

    private function isFresh(int $verifiedAt, int $now): bool
    {
        return $verifiedAt <= $now && $verifiedAt > $now - self::LIFETIME_SECONDS;
    }
}
