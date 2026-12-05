<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Ports\TotpAdministratorCodeRevocation;
use SP\Domain\Totp\UseCases\Dtos\RevokeTotpCodesByAdministratorCommand;
use SP\Domain\Totp\UseCases\RevokeTotpCodesByAdministratorUseCase;

#[Group('unitary')]
final class RevokeTotpCodesByAdministratorUseCaseTest extends TestCase
{
    #[Test]
    public function returnsTheTargetWhenRevocationCommits(): void
    {
        $generation = str_repeat('a', 32);
        $revocations = $this->createMock(TotpAdministratorCodeRevocation::class);
        $revocations->expects(self::once())->method('revokeByAdministrator')
            ->with(1, 2, 'verified-admin', '192.0.2.1', $generation)
            ->willReturn(true);

        $result = (new RevokeTotpCodesByAdministratorUseCase($revocations))->execute(
            new RevokeTotpCodesByAdministratorCommand(1, 2, 'verified-admin', '192.0.2.1', $generation)
        );

        self::assertSame(2, $result->targetUserId);
    }

    #[Test]
    #[TestWith([1, 1, 'verified-admin'])]
    #[TestWith([1, 2, ''])]
    public function rejectsSelfRevocationOrMissingVerification(int $actorId, int $targetId, string $login): void
    {
        $revocations = $this->createMock(TotpAdministratorCodeRevocation::class);
        $revocations->expects(self::never())->method('revokeByAdministrator');

        $this->expectException(TotpResetException::class);
        $this->expectExceptionCode(TotpResetException::DENIED);
        (new RevokeTotpCodesByAdministratorUseCase($revocations))->execute(
            new RevokeTotpCodesByAdministratorCommand($actorId, $targetId, $login, '192.0.2.1', null)
        );
    }

    #[Test]
    public function deniesRevocationWhenTheRepositoryDeclinesIt(): void
    {
        $revocations = $this->createStub(TotpAdministratorCodeRevocation::class);
        $revocations->method('revokeByAdministrator')->willReturn(false);

        $this->expectException(TotpResetException::class);
        $this->expectExceptionCode(TotpResetException::DENIED);
        (new RevokeTotpCodesByAdministratorUseCase($revocations))->execute(
            new RevokeTotpCodesByAdministratorCommand(1, 2, 'verified-admin', '192.0.2.1', null)
        );
    }
}
