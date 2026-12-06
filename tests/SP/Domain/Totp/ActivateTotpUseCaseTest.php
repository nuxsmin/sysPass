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

namespace SP\Tests\Domain\Totp;

use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\TotpSelfEnrollment;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\UseCases\ActivateTotpUseCase;
use SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand;

#[Group('unitary')]
final class ActivateTotpUseCaseTest extends TestCase
{
    #[Test]
    public function rejectsWrongCommandType(): void
    {
        $useCase = new ActivateTotpUseCase(
            self::createStub(TotpEnrollmentRepository::class),
            self::createStub(TotpSelfEnrollment::class),
            self::createStub(WebTotpRecoveryRepository::class),
            self::createStub(TotpSeedConfirmation::class),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Expected an authenticator activation command');
        $useCase->execute(new class implements Command {
        });
    }

    #[Test]
    public function activatesPreservedInactiveEnrollmentAfterProofOfPossession(): void
    {
        $seed = str_repeat("\x44", 20);
        $expectedCodes = ['v1-01-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'];
        $step = intdiv(time(), 30);

        $stored = $this->createMock(TotpEnrollmentRepository::class);
        $stored->expects(self::once())
            ->method('find')
            ->with(9)
            ->willReturn(new TotpEnrollment(9, false, $seed));

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(9)->willReturn(true);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())
            ->method('matchingStep')
            ->with($seed, '654321', self::isInt())
            ->willReturn($step);

        $command = new ActivateTotpCommand(9, '654321', str_repeat('a', 64), 'gen-1', '127.0.0.1');
        $enrollments = $this->createMock(TotpSelfEnrollment::class);
        $enrollments->expects(self::once())
            ->method('activateInactive')
            ->with($command, $step)
            ->willReturn($expectedCodes);

        $result = (new ActivateTotpUseCase($stored, $enrollments, $state, $confirmation))->execute($command);

        self::assertSame(9, $result->userId);
        self::assertSame($expectedCodes, $result->codes);
    }

    #[Test]
    public function rejectsAbsentOrAlreadyActiveEnrollment(): void
    {
        $stored = $this->createMock(TotpEnrollmentRepository::class);
        $stored->expects(self::once())
            ->method('find')
            ->with(9)
            ->willReturn(new TotpEnrollment(9, true, str_repeat("\x55", 20)));

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(9)->willReturn(true);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::never())->method('matchingStep');

        $enrollments = $this->createMock(TotpSelfEnrollment::class);
        $enrollments->expects(self::never())->method('activateInactive');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::DENIED);
        $this->expectExceptionMessage('Authenticator setup unavailable');

        (new ActivateTotpUseCase($stored, $enrollments, $state, $confirmation))->execute(
            new ActivateTotpCommand(9, '654321', str_repeat('b', 64), null, '127.0.0.1'),
        );
    }

    #[Test]
    public function rejectsInvalidTotpCodeWithInvalidCodeException(): void
    {
        $seed = str_repeat("\x66", 20);

        $stored = $this->createMock(TotpEnrollmentRepository::class);
        $stored->expects(self::once())
            ->method('find')
            ->with(9)
            ->willReturn(new TotpEnrollment(9, false, $seed));

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(9)->willReturn(true);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())->method('matchingStep')->willReturn(null);

        $enrollments = $this->createMock(TotpSelfEnrollment::class);
        $enrollments->expects(self::never())->method('activateInactive');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new ActivateTotpUseCase($stored, $enrollments, $state, $confirmation))->execute(
            new ActivateTotpCommand(9, '000000', str_repeat('c', 64), null, '127.0.0.1'),
        );
    }

    #[Test]
    public function rejectsRateLimitedAttemptBeforeReadingEnrollment(): void
    {
        $stored = $this->createMock(TotpEnrollmentRepository::class);
        $stored->expects(self::never())->method('find');

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(9)->willReturn(false);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::never())->method('matchingStep');

        $enrollments = $this->createMock(TotpSelfEnrollment::class);
        $enrollments->expects(self::never())->method('activateInactive');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new ActivateTotpUseCase($stored, $enrollments, $state, $confirmation))->execute(
            new ActivateTotpCommand(9, '654321', str_repeat('d', 64), null, '127.0.0.1'),
        );
    }

    #[Test]
    public function rejectsInvalidActorOrEmptyCredentialRevision(): void
    {
        $stored = $this->createMock(TotpEnrollmentRepository::class);
        $stored->expects(self::never())->method('find');

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::never())->method('reserveAttempt');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::DENIED);
        $this->expectExceptionMessage('Authenticator setup unavailable');

        (new ActivateTotpUseCase(
            $stored,
            self::createStub(TotpSelfEnrollment::class),
            $state,
            self::createStub(TotpSeedConfirmation::class),
        ))->execute(new ActivateTotpCommand(9, '654321', '', null, '127.0.0.1'));
    }
}
