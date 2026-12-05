<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Ports\TotpEnrollmentDisable;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpResult;

/** @implements UseCase<DisableTotpCommand, DisableTotpResult> */
final readonly class DisableTotpUseCase implements UseCase
{
    public function __construct(private TotpEnrollmentDisable $enrollments)
    {
    }

    public function execute(Command $command): DisableTotpResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof DisableTotpCommand) {
            throw new LogicException('Expected an authenticator disable command');
        }

        $selfService = $command->verifiedLogin === null;
        if ($command->actorId <= 0 || $command->targetId <= 0
            || $selfService !== ($command->actorId === $command->targetId)
            || $command->verifiedLogin === ''
        ) {
            throw TotpDisableException::denied();
        }
        if (!$command->proof->permits($command->actorId, $command->sessionBinding, TotpMutationPurpose::Disable, time())) {
            throw TotpDisableException::actorProofInvalid();
        }
        if (!$this->enrollments->disable($command)) {
            throw TotpDisableException::denied();
        }

        return new DisableTotpResult($command->targetId);
    }
}
