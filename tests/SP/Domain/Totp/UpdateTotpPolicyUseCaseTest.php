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
use SP\Domain\Totp\Dtos\TotpPolicyState;
use SP\Domain\Totp\Exceptions\TotpPolicyException;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult;
use SP\Domain\Totp\UseCases\UpdateTotpPolicyUseCase;

#[Group('unitary')]
final class UpdateTotpPolicyUseCaseTest extends TestCase
{
    #[Test]
    public function rejectsWrongCommandType(): void
    {
        $useCase = new UpdateTotpPolicyUseCase(self::createStub(TotpPolicyRepository::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Expected a TOTP policy update command');
        $useCase->execute(new class implements Command {
        });
    }

    #[Test]
    public function rejectsNonPositiveActorBeforeCallingStorage(): void
    {
        $repository = $this->createMock(TotpPolicyRepository::class);
        $repository->expects(self::never())->method('updatePolicy');

        $this->expectException(TotpPolicyException::class);
        $this->expectExceptionCode(TotpPolicyException::DENIED);
        $this->expectExceptionMessage('You don\'t have permission to do this operation');

        (new UpdateTotpPolicyUseCase($repository))->execute(
            new UpdateTotpPolicyCommand(0, true, '127.0.0.1', null, null, actorIsAdminApp: true),
        );
    }

    #[Test]
    public function failsClosedWhenActorIsAdminAppIsOmittedOrFalse(): void
    {
        $repository = $this->createMock(TotpPolicyRepository::class);
        $repository->expects(self::never())->method('updatePolicy');

        $this->expectException(TotpPolicyException::class);
        $this->expectExceptionCode(TotpPolicyException::DENIED);
        $this->expectExceptionMessage('You don\'t have permission to do this operation');

        (new UpdateTotpPolicyUseCase($repository))->execute(
            new UpdateTotpPolicyCommand(1, true, '127.0.0.1', null, null),
        );
    }

    #[Test]
    public function rejectsEnablingMandatoryPolicyWhileMaintenanceRemainsActive(): void
    {
        $repository = $this->createMock(TotpPolicyRepository::class);
        $repository->expects(self::once())->method('current')->willReturn(new TotpPolicyState(false, null));
        $repository->expects(self::never())->method('updatePolicy');

        $this->expectException(TotpPolicyException::class);
        $this->expectExceptionCode(TotpPolicyException::MAINTENANCE_ACTIVE);
        $this->expectExceptionMessage('Disable maintenance mode before enabling mandatory two-factor authentication');

        (new UpdateTotpPolicyUseCase($repository))->execute(
            new UpdateTotpPolicyCommand(1, true, '127.0.0.1', 'actor-gen', null, actorIsAdminApp: true, maintenanceActive: true),
        );
    }

    #[Test]
    public function returnsUnchangedNoOpWhenPolicyAlreadyMatchesTargetState(): void
    {
        $current = new TotpPolicyState(true, str_repeat('e', 32));
        $repository = $this->createMock(TotpPolicyRepository::class);
        $repository->expects(self::once())->method('current')->willReturn($current);
        $repository->expects(self::never())->method('updatePolicy');

        $result = (new UpdateTotpPolicyUseCase($repository))->execute(
            new UpdateTotpPolicyCommand(1, true, '127.0.0.1', 'actor-gen', str_repeat('e', 32), actorIsAdminApp: true),
        );

        self::assertFalse($result->changed);
        self::assertSame($current, $result->policy);
    }

    #[Test]
    public function reportsNoChangeWhenAnotherAdministratorAlreadyDisabledPolicy(): void
    {
        $generation = str_repeat('e', 32);
        $policy = $this->createMock(TotpPolicyRepository::class);
        $policy->method('current')->willReturn(new TotpPolicyState(true, $generation));
        $policy->expects(self::once())->method('updatePolicy')->willReturnCallback(
            static fn() => new UpdateTotpPolicyResult(
                new TotpPolicyState(false, $generation),
                false,
            ),
        );

        $result = (new UpdateTotpPolicyUseCase($policy))->execute(
            new UpdateTotpPolicyCommand(1, false, '127.0.0.1', null, $generation, actorIsAdminApp: true),
        );

        self::assertFalse($result->changed);
        self::assertFalse($result->policy->mandatory);
    }

    #[Test]
    public function delegatesUpdateAndReturnsCommittedState(): void
    {
        $expected = new TotpPolicyState(true, str_repeat('f', 32));
        $command = new UpdateTotpPolicyCommand(1, true, '127.0.0.1', 'actor-gen', null, actorIsAdminApp: true);

        $repository = $this->createMock(TotpPolicyRepository::class);
        $repository->expects(self::once())->method('current')->willReturn(new TotpPolicyState(false, null));
        $repository->expects(self::once())
            ->method('updatePolicy')
            ->with($command)
            ->willReturn(new UpdateTotpPolicyResult($expected, true));

        $result = (new UpdateTotpPolicyUseCase($repository))->execute($command);

        self::assertTrue($result->changed);
        self::assertTrue($result->policy->mandatory);
        self::assertSame($expected->sessionGeneration, $result->policy->sessionGeneration);
    }
}
