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
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\UseCases\ConfirmMandatoryTotpEnrollmentUseCase;
use SP\Domain\Totp\UseCases\Dtos\ConfirmMandatoryTotpEnrollmentCommand;

#[Group('unitary')]
final class ConfirmMandatoryTotpEnrollmentUseCaseTest extends TestCase
{
    #[Test]
    public function rejectsWrongCommandType(): void
    {
        $useCase = new ConfirmMandatoryTotpEnrollmentUseCase(
            self::createStub(WebTotpRecoveryRepository::class),
            self::createStub(TotpSeedConfirmation::class),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Expected a mandatory authenticator enrollment confirmation command');
        $useCase->execute(new class implements Command {
        });
    }

    #[Test]
    public function confirmsVerifiedMandatorySeedAndReturnsRecoveryCodes(): void
    {
        $seed = str_repeat("\x12", 20);
        $now = time();
        $step = intdiv($now, 30);
        $expectedCodes = ['v1-01-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];
        $wrapper = static function (): void {
        };

        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(11)->willReturn(true);
        $state->expects(self::once())
            ->method('confirmMandatoryEnrollment')
            ->with(
                self::callback(static fn(TotpEnrollment $e): bool => $e->userId === 11 && $e->active && $e->seed === $seed),
                $now - 5,
                $now - 2,
                $step,
                '198.51.100.20',
                'actor-generation',
                'policy-generation',
                $wrapper,
            )
            ->willReturn($expectedCodes);

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())
            ->method('matchingStep')
            ->with($seed, '123456', self::isInt())
            ->willReturn($step);

        $result = (new ConfirmMandatoryTotpEnrollmentUseCase($state, $confirmation))->execute(
            new ConfirmMandatoryTotpEnrollmentCommand(11, $seed, '123456', $now - 5, $now - 2, '198.51.100.20', 'actor-generation', 'policy-generation', $wrapper),
        );

        self::assertSame(11, $result->userId);
        self::assertSame($expectedCodes, $result->codes);
    }

    #[Test]
    public function rejectsInvalidTotpCodeWithInvalidCodeException(): void
    {
        $seed = str_repeat("\x22", 20);
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(11)->willReturn(true);
        $state->expects(self::never())->method('confirmMandatoryEnrollment');

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::once())->method('matchingStep')->willReturn(null);

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new ConfirmMandatoryTotpEnrollmentUseCase($state, $confirmation))->execute(
            new ConfirmMandatoryTotpEnrollmentCommand(11, $seed, '000000', time(), time(), '127.0.0.1', null, null),
        );
    }

    #[Test]
    public function rejectsRateLimitedAttemptBeforeCodeCheck(): void
    {
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::once())->method('reserveAttempt')->with(11)->willReturn(false);
        $state->expects(self::never())->method('confirmMandatoryEnrollment');

        $confirmation = $this->createMock(TotpSeedConfirmation::class);
        $confirmation->expects(self::never())->method('matchingStep');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::INVALID_CODE);
        $this->expectExceptionMessage('Enter a new code and try again. Wait one minute if attempts are limited.');

        (new ConfirmMandatoryTotpEnrollmentUseCase($state, $confirmation))->execute(
            new ConfirmMandatoryTotpEnrollmentCommand(11, str_repeat("\x33", 20), '123456', time(), time(), '127.0.0.1', null, null),
        );
    }

    #[Test]
    public function rejectsInvalidSeedOrStorageDenial(): void
    {
        $state = $this->createMock(WebTotpRecoveryRepository::class);
        $state->expects(self::never())->method('reserveAttempt');
        $state->expects(self::never())->method('confirmMandatoryEnrollment');

        $this->expectException(TotpEnrollException::class);
        $this->expectExceptionCode(TotpEnrollException::DENIED);
        $this->expectExceptionMessage('Authenticator setup unavailable');

        (new ConfirmMandatoryTotpEnrollmentUseCase(
            $state,
            self::createStub(TotpSeedConfirmation::class),
        ))->execute(
            new ConfirmMandatoryTotpEnrollmentCommand(11, 'short', '123456', time(), time(), '127.0.0.1', null, null),
        );
    }
}
