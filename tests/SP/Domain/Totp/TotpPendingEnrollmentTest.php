<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Dtos\TotpCandidateFlow;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\Totp\Services\TotpPendingEnrollment;

#[Group('unitary')]
final class TotpPendingEnrollmentTest extends TestCase
{
    #[Test]
    public function testPendingResetTakesPrecedenceOverMandatoryEnrollment(): void
    {
        $userId = 42;
        $marker = 'pending-reset';
        $policy = $this->createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $recovery = $this->createMock(TotpRecoveryService::class);
        $recovery->expects(self::once())->method('resetMarker')->with($userId)->willReturn($marker);
        $recovery->method('hasEnrollment')->willReturn(false);

        self::assertSame(
            ['flow' => TotpCandidateFlow::Reset, 'marker' => $marker],
            (new TotpPendingEnrollment($recovery, $policy))->resolve($userId)
        );
    }

    #[Test]
    #[TestWith([true, false, TotpCandidateFlow::Mandatory], 'mandatory policy for an unenrolled user')]
    #[TestWith([true, true, null], 'mandatory policy for an enrolled user')]
    #[TestWith([false, false, null], 'optional policy for an unenrolled user')]
    public function testResolutionWithoutPendingReset(
        bool $mandatory,
        bool $enrolled,
        ?TotpCandidateFlow $expectedFlow
    ): void {
        $userId = 42;
        $policy = $this->createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn($mandatory);
        $recovery = $this->createMock(TotpRecoveryService::class);
        $recovery->expects(self::once())->method('resetMarker')->with($userId)->willReturn(null);
        $recovery->expects($mandatory ? self::once() : self::never())
            ->method('hasEnrollment')
            ->with($userId)
            ->willReturn($enrolled);

        $expected = $expectedFlow === null ? null : ['flow' => $expectedFlow, 'marker' => null];
        self::assertSame($expected, (new TotpPendingEnrollment($recovery, $policy))->resolve($userId));
    }
}
