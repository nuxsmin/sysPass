<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Ports\TotpAdministratorCodeRevocation;
use SP\Domain\Totp\UseCases\Dtos\RevokeTotpCodesByAdministratorCommand;
use SP\Domain\Totp\UseCases\Dtos\RevokeTotpCodesByAdministratorResult;

/** @implements UseCase<RevokeTotpCodesByAdministratorCommand, RevokeTotpCodesByAdministratorResult> */
final readonly class RevokeTotpCodesByAdministratorUseCase implements UseCase
{
    public function __construct(private TotpAdministratorCodeRevocation $revocations)
    {
    }

    public function execute(Command $command): RevokeTotpCodesByAdministratorResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof RevokeTotpCodesByAdministratorCommand) {
            throw new LogicException('Expected a Web administrator recovery-code revocation command');
        }

        if ($command->actorId <= 0 || $command->targetId <= 0
            || $command->actorId === $command->targetId || $command->verifiedLogin === ''
        ) {
            throw TotpResetException::denied();
        }
        if (!$this->revocations->revokeByAdministrator(
            $command->actorId,
            $command->targetId,
            $command->verifiedLogin,
            $command->ipAddress,
            $command->actorSessionGeneration,
        )) {
            throw TotpResetException::denied();
        }

        return new RevokeTotpCodesByAdministratorResult($command->targetId);
    }
}
