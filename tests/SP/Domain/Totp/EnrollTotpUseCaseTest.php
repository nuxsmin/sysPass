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
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\TotpSelfEnrollment;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand;
use SP\Domain\Totp\UseCases\EnrollTotpUseCase;

#[Group('unitary')]
final class EnrollTotpUseCaseTest extends TestCase
{
    #[Test]
    public function rejectsWrongCommandType(): void
    {
        $useCase = new EnrollTotpUseCase(
            self::createStub(TotpSelfEnrollment::class),
            self::createStub(WebTotpRecoveryRepository::class),
            self::createStub(TotpSeedConfirmation::class),
        );

        $this->expectException(LogicException::class);
        $useCase->execute(new class implements Command {
        });
    }

    #[Test]
    public function enrollsVerifiedSeedAndReturnsRecoveryCodes(): void
    {
        $seed = str_repeat("\x11", 20);
        $now = time();
        $expectedCodes = ['v1-01-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(7)->willReturn(true);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())
            ->method('matchingStep')
            ->with($seed, '123456', self::isInt())
            ->willReturn(intdiv($now, 30));

        $enrollmentPort = new class($expectedCodes) implements TotpSelfEnrollment {
            public ?EnrollTotpCommand $capturedCommand = null;
            public ?int $capturedStep = null;

            /** @param list<string> $codes */
            public function __construct(private readonly array $codes)
            {
            }

            public function enroll(EnrollTotpCommand $command, int $confirmedStep): ?array
            {
                $this->capturedCommand = $command;
                $this->capturedStep = $confirmedStep;

                return $this->codes;
            }

            public function activateInactive(ActivateTotpCommand $command, int $confirmedStep): ?array
            {
                return null;
            }
        };

        $command = new EnrollTotpCommand(
            7,
            $seed,
            '123456',
            $now,
            str_repeat('a', 64),
            null,
            '127.0.0.1',
        );
        $useCase = new EnrollTotpUseCase($enrollmentPort, $state, $confirmation);
        $result = $useCase->execute($command);

        self::assertSame(7, $result->userId);
        self::assertSame($expectedCodes, $result->codes);
        self::assertSame($command, $enrollmentPort->capturedCommand);
        self::assertSame(intdiv($now, 30), $enrollmentPort->capturedStep);
    }

    #[Test]
    public function rejectsInvalidTotpCodeWithInvalidCodeException(): void
    {
        $seed = str_repeat("\x22", 20);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(7)->willReturn(true);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())->method('matchingStep')->willReturn(null);

        $enrollmentPort = $this->createMock(TotpSelfEnrollment::class);
        $enrollmentPort->expects(self::never())->method('enroll');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new EnrollTotpUseCase($enrollmentPort, $state, $confirmation))->execute(new EnrollTotpCommand(
            7,
            $seed,
            '000000',
            time(),
            str_repeat('b', 64),
            null,
            '127.0.0.1',
        ));
    }

    #[Test]
    public function rejectsRateLimitedAttemptBeforeCodeCheck(): void
    {
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(7)->willReturn(false);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::never())->method('matchingStep');

        $enrollmentPort = $this->createMock(TotpSelfEnrollment::class);
        $enrollmentPort->expects(self::never())->method('enroll');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new EnrollTotpUseCase($enrollmentPort, $state, $confirmation))->execute(new EnrollTotpCommand(
            7,
            str_repeat("\x33", 20),
            '123456',
            time(),
            str_repeat('c', 64),
            null,
            '127.0.0.1',
        ));
    }

    #[Test]
    public function rejectsInvalidInputAndStorageDenial(): void
    {
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::never())->method('reserveAttempt');
        $confirmation = self::createStub(TotpSeedConfirmation::class);
        $enrollmentPort = $this->createMock(TotpSelfEnrollment::class);
        $enrollmentPort->expects(self::never())->method('enroll');

        $useCase = new EnrollTotpUseCase($enrollmentPort, $state, $confirmation);

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::DENIED);
        $this->expectExceptionMessage('Authenticator setup unavailable');

        $useCase->execute(new EnrollTotpCommand(
            7,
            'short',
            '123456',
            time(),
            str_repeat('d', 64),
            null,
            '',
        ));
    }
}
