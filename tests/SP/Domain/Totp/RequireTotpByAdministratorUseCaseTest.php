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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Totp\Exceptions\TotpRequireException;
use SP\Domain\Totp\Ports\TotpAdministratorEnrollmentRequirement;
use SP\Domain\Totp\UseCases\Dtos\RequireTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\RequireTotpByAdministratorUseCase;

#[Group('unitary')]
final class RequireTotpByAdministratorUseCaseTest extends TestCase
{
    #[Test]
    public function rejectsWrongCommandType(): void
    {
        $useCase = new RequireTotpByAdministratorUseCase(
            self::createStub(TotpAdministratorEnrollmentRequirement::class),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Expected a Web administrator TOTP requirement command');
        $useCase->execute(new class implements Command {
        });
    }

    #[Test]
    #[TestWith([1, 2, 'alice', true])]
    #[TestWith([1, 1, 'admin', false])]
    #[TestWith([0, 2, 'alice', false])]
    #[TestWith([1, 0, 'alice', false])]
    #[TestWith([1, 2, '', false])]
    public function validatesActorTargetAndLoginBeforeCallingStorage(
        int $actorId,
        int $targetId,
        string $login,
        bool $allowed,
    ): void {
        $storage = new class implements TotpAdministratorEnrollmentRequirement {
            public bool $called = false;

            public function requireByAdministrator(
                int $actorId,
                int $targetId,
                string $verifiedLogin,
                string $ipAddress,
                ?string $actorSessionGeneration,
            ): bool {
                $this->called = true;

                return true;
            }
        };

        $useCase = new RequireTotpByAdministratorUseCase($storage);
        $command = new RequireTotpByAdministratorCommand($actorId, $targetId, $login, '127.0.0.1', null);
        if (!$allowed) {
            $this->expectException(TotpRequireException::class);
            $this->expectExceptionCode(TotpRequireException::DENIED);
            $this->expectExceptionMessage('Authenticator requirement unavailable');
        }

        try {
            self::assertSame($targetId, $useCase->execute($command)->targetId);
        } finally {
            self::assertSame($allowed, $storage->called);
        }
    }

    #[Test]
    public function deniesWhenStorageRejectsRequirement(): void
    {
        $storage = $this->createMock(TotpAdministratorEnrollmentRequirement::class);
        $storage->expects(self::once())->method('requireByAdministrator')->willReturn(false);

        $this->expectException(TotpRequireException::class);
        $this->expectExceptionCode(TotpRequireException::DENIED);
        $this->expectExceptionMessage('Authenticator requirement unavailable');

        (new RequireTotpByAdministratorUseCase($storage))->execute(
            new RequireTotpByAdministratorCommand(1, 2, 'alice', '127.0.0.1', 'gen'),
        );
    }
}
