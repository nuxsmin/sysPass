<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Services;

use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;

final readonly class TotpRecovery implements TotpRecoveryService
{
    public function __construct(
        private TotpEnrollmentRepository $enrollments,
        private TotpRecoveryRepository $recovery,
        private WebTotpRecoveryRepository $state,
        private TotpSeedConfirmation $confirmation,
        private TotpPolicyRepository $policy,
    ) {
    }

    public function resetMarker(int $userId): ?string
    {
        return $this->state->resetMarker($userId);
    }

    public function hasEnrollment(int $userId): bool
    {
        return $this->state->hasEnrollment($userId);
    }

    public function hasActiveEnrollment(int $userId): bool
    {
        // A disappearance between policy inspection and key staging is ambiguous.
        $enrollment = $this->enrollments->find($userId);

        return $enrollment === null || $enrollment->active;
    }

    public function recover(int $userId, #[\SensitiveParameter] string $code, ?TotpRecoveryVersion $expected = null): ?TotpRecoveryVersion
    {
        $version = $this->admitSignIn($userId);

        return $version !== null && ($expected === null || $expected == $version)
            && $this->recovery->consume($version, $code) ? $version : null;
    }

    public function verifyAuthenticator(int $userId, #[\SensitiveParameter] string $code, ?TotpRecoveryVersion $expected = null): ?TotpRecoveryVersion
    {
        $version = $this->admitSignIn($userId);
        $enrollment = $version !== null && ($expected === null || $expected == $version)
            ? $this->enrollments->find($userId)
            : null;
        if ($enrollment === null || (!$enrollment->active && !$this->policy->isMandatory())) {
            return null;
        }
        $step = $this->confirmation->matchingStep($enrollment->seed, $code, time());

        return $step !== null && $this->state->consumeTotpStep($version, $step) ? $version : null;
    }

    private function admitSignIn(int $userId): ?TotpRecoveryVersion
    {
        return $this->state->resetMarker($userId) === null && $this->state->reserveAttempt($userId)
            ? $this->recovery->currentVersion($userId)
            : null;
    }

    public function regenerate(int $userId, string $binding, TotpMutationProof $proof): ?array
    {
        return $this->recovery->regenerate($userId, $binding, $proof);
    }

    public function replace(
        int $userId,
        string $binding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
    ): ?array {
        $step = $this->confirmSeed($userId, $seed, $code);
        if ($step === null) {
            return null;
        }

        return $this->state->replaceAndIssue($userId, $binding, $proof, new TotpEnrollment($userId, true, $seed), $step);
    }

    public function confirmReset(
        int $userId,
        string $marker,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
        ?callable $commitWrapper = null,
        string $ipAddress = '',
    ): ?array {
        $step = $this->confirmSeed($userId, $seed, $code);
        if ($step === null) {
            return null;
        }

        return $this->state->confirmReset(
            new TotpEnrollment($userId, true, $seed),
            $marker,
            $primaryVerifiedAt,
            $seedCreatedAt,
            $step,
            $commitWrapper,
            $ipAddress,
        );
    }

    private function confirmSeed(
        int $userId,
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
    ): ?int {
        return $this->state->reserveAttempt($userId) && strlen($seed) === 20
            ? $this->confirmation->matchingStep($seed, $code, time())
            : null;
    }
}
