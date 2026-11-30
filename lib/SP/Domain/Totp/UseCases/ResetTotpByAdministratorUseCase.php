<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Ports\TotpAdministratorReset;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorCommand;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpByAdministratorResult;

/** @implements UseCase<ResetTotpByAdministratorCommand, ResetTotpByAdministratorResult> */
final readonly class ResetTotpByAdministratorUseCase implements UseCase
{
    public function __construct(private TotpAdministratorReset $resets)
    {
    }

    public function execute(Command $command): ResetTotpByAdministratorResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof ResetTotpByAdministratorCommand) {
            throw new LogicException('Expected a Web administrator reset command');
        }

        if ($command->actorId <= 0 || $command->targetId <= 0
            || $command->actorId === $command->targetId || $command->verifiedLogin === ''
        ) {
            throw TotpResetException::denied();
        }
        if (!$this->resets->resetByAdministrator(
            $command->actorId,
            $command->targetId,
            $command->verifiedLogin,
            $command->ipAddress,
            $command->actorSessionGeneration,
        )) {
            throw TotpResetException::denied();
        }

        return new ResetTotpByAdministratorResult($command->targetId);
    }
}
