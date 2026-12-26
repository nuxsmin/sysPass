<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Ports;

use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Dtos\WebSessionState;

interface WebTotpRecoveryRepository
{
    public function resetMarker(int $userId): ?string;

    /** @throws NoSuchItemException When an enabled User is required but the User or a valid assigned profile is unavailable. */
    public function sessionGeneration(int $userId, bool $requireEnabledUser = false): ?string;

    /** @throws NoSuchItemException When the enabled User or a valid assigned profile is unavailable. */
    public function enabledSessionState(int $userId): WebSessionState;

    public function hasEnrollment(int $userId): bool;

    /** Reserve an attempt durably before any second-factor verifier work. */
    public function reserveAttempt(int $userId): bool;

    /** Commit the accepted counter once under the enrollment lock. */
    public function consumeTotpStep(TotpRecoveryVersion $version, int $step): bool;

    /** @return list<string>|null Codes returned only after commit. */
    public function confirmReset(
        #[\SensitiveParameter] TotpEnrollment $enrollment,
        string $marker,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        int $confirmedStep,
        ?callable $commitWrapper = null,
        string $ipAddress = '',
    ): ?array;

    /** @return list<string>|null Codes returned only after commit. */
    public function confirmMandatoryEnrollment(
        #[\SensitiveParameter] TotpEnrollment $enrollment,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        int $confirmedStep,
        string $ipAddress,
        ?string $actorSessionGeneration,
        ?string $policySessionGeneration,
        ?callable $commitWrapper = null,
    ): ?array;

    /** @return list<string>|null Codes returned only after commit. */
    public function replaceAndIssue(
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] TotpEnrollment $replacement,
        int $confirmedStep,
    ): ?array;
}
