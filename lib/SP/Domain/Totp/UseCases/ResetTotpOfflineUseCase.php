<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpOfflineCommand;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpOfflineResult;

/** @implements UseCase<ResetTotpOfflineCommand, ResetTotpOfflineResult> */
final readonly class ResetTotpOfflineUseCase implements UseCase
{
    public function __construct(private OfflineTotpAdministratorReset $resets)
    {
    }

    public function execute(Command $command): ResetTotpOfflineResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof ResetTotpOfflineCommand) {
            throw new LogicException('Expected an offline administrator reset command');
        }

        if (!$this->resets->resetLastAdministrator(
            $command->case,
            $command->uid,
            $command->userNamespace
        )) {
            throw TotpResetException::denied();
        }

        return new ResetTotpOfflineResult($command->case->operationId);
    }
}
