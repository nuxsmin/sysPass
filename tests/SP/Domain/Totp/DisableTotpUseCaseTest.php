<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Ports\TotpEnrollmentDisable;
use SP\Domain\Totp\UseCases\DisableTotpUseCase;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;

#[Group('unitary')]
final class DisableTotpUseCaseTest extends TestCase
{
    public function testExpiredProofRequestsFreshVerificationWithoutWriting(): void
    {
        $storage = $this->createMock(TotpEnrollmentDisable::class);
        $storage->expects(self::never())->method('disable');
        $expiredAt = time() - 301;
        $proof = new TotpMutationProof(
            TotpRecoveryVersion::initial(7),
            'session',
            TotpMutationPurpose::PasswordAndAuthenticator,
            $expiredAt,
            $expiredAt,
            TotpMutationProof::credentialRevision('synthetic verifier'),
        );

        $this->expectException(TotpDisableException::class);
        $this->expectExceptionCode(TotpDisableException::ACTOR_PROOF_INVALID);
        (new DisableTotpUseCase($storage))->execute(new DisableTotpCommand(7, 7, null, '', null, 'session', $proof));
    }

    #[Test]
    #[TestWith([7, null, true])]
    #[TestWith([8, 'verified-user', true])]
    #[TestWith([7, 'verified-user', false])]
    #[TestWith([8, null, false])]
    public function validatesActorAndTargetBeforeCallingStorage(int $target, ?string $login, bool $allowed): void
    {
        $storage = new class implements TotpEnrollmentDisable {
            public ?DisableTotpCommand $received = null;

            public function disable(DisableTotpCommand $command): bool
            {
                $this->received = $command;
                return true;
            }
        };
        $useCase = new DisableTotpUseCase($storage);
        $now = time();
        $proof = new TotpMutationProof(
            TotpRecoveryVersion::initial(7),
            'session',
            TotpMutationPurpose::PasswordAndAuthenticator,
            $now,
            $now,
            TotpMutationProof::credentialRevision('synthetic verifier'),
        );
        $command = new DisableTotpCommand(7, $target, $login, '', null, 'session', $proof);
        if (!$allowed) {
            $this->expectException(TotpDisableException::class);
        }
        try {
            self::assertSame($target, $useCase->execute($command)->targetId);
        } finally {
            self::assertSame($allowed ? $command : null, $storage->received);
        }
    }
}
