<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Models\OfflineTotpResetCase;
use SP\Domain\Totp\Models\TotpResetUser;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpOfflineCommand;
use SP\Domain\Totp\UseCases\ResetTotpByAdministratorUseCase;
use SP\Domain\Totp\UseCases\ResetTotpOfflineUseCase;
use SP\Tests\Stubs\InMemoryTotpAdministratorResets;

#[Group('unitary')]
final class ResetTotpUseCasesTest extends TestCase
{
    public function testAdministratorResetReturnsTheTargetUser(): void
    {
        $resets = new InMemoryTotpAdministratorResets(2);
        $generation = str_repeat('a', 32);
        $result = (new ResetTotpByAdministratorUseCase($resets))->execute(
            new ResetTotpByAdministratorCommand(1, 2, 'verified', '127.0.0.1', $generation)
        );

        self::assertSame(2, $result->targetUserId);
        self::assertSame([[1, 2, 'verified', '127.0.0.1', $generation]], $resets->committed);
    }

    public function testAdministratorCannotResetThemselves(): void
    {
        $resets = new InMemoryTotpAdministratorResets(2);
        $this->expectException(TotpResetException::class);
        $this->expectExceptionCode(TotpResetException::DENIED);
        try {
            (new ResetTotpByAdministratorUseCase($resets))->execute(
                new ResetTotpByAdministratorCommand(2, 2, 'verified', '127.0.0.1', null)
            );
        } finally {
            self::assertSame([], $resets->committed);
        }
    }

    public function testOfflineResetReturnsTheOperationIdAndPreservesAttribution(): void
    {
        $case = $this->case();
        $resets = new InMemoryTotpAdministratorResets(2);
        $result = (new ResetTotpOfflineUseCase($resets))->execute(new ResetTotpOfflineCommand($case, 123, 'synthetic'));

        self::assertSame($case->operationId, $result->operationId);
        self::assertSame([[$case, 123, 'synthetic']], $resets->committed);
    }

    public function testOfflineResetDeniesAStaleCaseWithADomainCode(): void
    {
        $resets = new InMemoryTotpAdministratorResets(null);
        $this->expectException(TotpResetException::class);
        $this->expectExceptionCode(TotpResetException::DENIED);
        (new ResetTotpOfflineUseCase($resets))->execute(new ResetTotpOfflineCommand($this->case(), null, null));
    }

    #[TestWith([true, false, true, true, false, true])]
    #[TestWith([false, false, true, true, false, false])]
    #[TestWith([true, true, true, true, false, false])]
    #[TestWith([true, false, false, true, false, false])]
    #[TestWith([true, false, true, false, false, false])]
    #[TestWith([true, false, true, true, true, false])]
    public function testOfflineEligibilityDependsOnLockedFacts(
        bool $administrator,
        bool $disabled,
        bool $activeEnrollment,
        bool $codesRevoked,
        bool $resetPending,
        bool $allowed,
    ): void {
        self::assertSame($allowed, (new TotpResetUser(2, 'verified', $administrator, $disabled))
            ->mayResetOffline($activeEnrollment, $codesRevoked, $resetPending));
    }

    private function case(): OfflineTotpResetCase
    {
        $hash = $this->createStub(HashService::class);
        $hash->method('signMessage')->willReturn('synthetic-tag');

        return new OfflineTotpResetCase(2, 'verified', [], $hash);
    }
}
