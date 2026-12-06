<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\Services\TotpRecovery;

#[Group('unitary')]
final class TotpRecoveryTest extends TestCase
{
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function returnsTheCapturedVersionOnlyWhenTheRecoveryCodeIsConsumed(bool $consumed): void
    {
        $version = TotpRecoveryVersion::initial(7);
        $code = 'synthetic-recovery-code';
        $state = $this->createStub(WebTotpRecoveryRepository::class);
        $state->method('reserveAttempt')->willReturn(true);
        $codes = $this->createMock(TotpRecoveryRepository::class);
        $codes->method('currentVersion')->willReturn($version);
        $codes->expects(self::once())->method('consume')->with($version, $code)->willReturn($consumed);

        self::assertSame($consumed ? $version : null, $this->recovery($state, $codes)->recover(7, $code, $version));
    }

    #[Test]
    #[TestWith(['pending-reset', true, false])]
    #[TestWith([null, false, false])]
    #[TestWith([null, true, true])]
    public function refusesToConsumeACodeForAnIneligibleChallenge(
        ?string $marker,
        bool $attemptAvailable,
        bool $stale,
    ): void {
        $version = TotpRecoveryVersion::initial(7);
        $state = $this->createStub(WebTotpRecoveryRepository::class);
        $state->method('resetMarker')->willReturn($marker);
        $state->method('reserveAttempt')->willReturn($attemptAvailable);
        $codes = $this->createMock(TotpRecoveryRepository::class);
        $codes->method('currentVersion')->willReturn($version);
        $codes->expects(self::never())->method('consume');

        self::assertNull($this->recovery($state, $codes)->recover(
            7,
            'synthetic-recovery-code',
            $stale ? $version->nextSet() : $version,
        ));
    }

    #[Test]
    #[TestWith([true, false, 42, true])]
    #[TestWith([false, true, 42, true])]
    #[TestWith([false, false, 42, false])]
    #[TestWith([true, false, null, false])]
    #[TestWith([true, false, 42, false])]
    public function acceptsAnEligibleAuthenticatorOnlyAfterTheStepCommits(
        bool $active,
        bool $mandatory,
        ?int $matchingStep,
        bool $committed,
    ): void {
        $version = TotpRecoveryVersion::initial(7);
        $enrollment = new TotpEnrollment(7, $active, str_repeat('s', 20));
        $code = '123456';
        $codes = $this->createStub(TotpRecoveryRepository::class);
        $codes->method('currentVersion')->willReturn($version);
        $enrollments = $this->createStub(TotpEnrollmentRepository::class);
        $enrollments->method('find')->willReturn($enrollment);
        $policy = $this->createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn($mandatory);
        $confirmation = $this->createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturn($matchingStep);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('reserveAttempt')->willReturn(true);
        if (($active || $mandatory) && $matchingStep !== null) {
            $state->expects(self::once())->method('consumeTotpStep')->with($version, $matchingStep)
                ->willReturn($committed);
        } else {
            $state->expects(self::never())->method('consumeTotpStep');
        }

        $recovery = new TotpRecovery($enrollments, $codes, $state, $confirmation, $policy);

        self::assertSame($committed ? $version : null, $recovery->verifyAuthenticator(7, $code, $version));
    }

    #[Test]
    #[TestWith([20, 42, ['new-synthetic-recovery-code']])]
    #[TestWith([20, null, null])]
    #[TestWith([19, 42, null])]
    public function issuesCodesOnlyAfterConfirmationOfTheNewEnrollment(
        int $seedLength,
        ?int $matchingStep,
        ?array $issuedCodes,
    ): void {
        $seed = str_repeat('s', $seedLength);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->method('reserveAttempt')->willReturn(true);
        $confirmation = $this->createStub(TotpSeedConfirmation::class);
        $confirmation->method('matchingStep')->willReturn($matchingStep);
        if ($issuedCodes === null) {
            $state->expects(self::never())->method('confirmReset');
        } else {
            $state->expects(self::once())->method('confirmReset')
                ->with(self::equalTo(new TotpEnrollment(7, true, $seed)), 'pending-reset', 100, 110, 42)
                ->willReturn($issuedCodes);
        }

        $recovery = $this->recovery($state, $this->createStub(TotpRecoveryRepository::class), $confirmation);

        self::assertSame($issuedCodes, $recovery->confirmReset(7, 'pending-reset', 100, 110, $seed, '123456'));
    }

    private function recovery(
        WebTotpRecoveryRepository $state,
        TotpRecoveryRepository $codes,
        ?TotpSeedConfirmation $confirmation = null,
    ): TotpRecovery {
        return new TotpRecovery(
            $this->createStub(TotpEnrollmentRepository::class),
            $codes,
            $state,
            $confirmation ?? $this->createStub(TotpSeedConfirmation::class),
            $this->createStub(TotpPolicyRepository::class),
        );
    }
}
