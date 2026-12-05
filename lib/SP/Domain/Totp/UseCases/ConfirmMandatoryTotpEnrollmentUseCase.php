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

namespace SP\Domain\Totp\UseCases;

use LogicException;
use SP\Domain\Common\Dtos\Command;
use SP\Domain\Common\Ports\UseCase;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\UseCases\Dtos\ConfirmMandatoryTotpEnrollmentCommand;
use SP\Domain\Totp\UseCases\Dtos\ConfirmMandatoryTotpEnrollmentResult;

/** @implements UseCase<ConfirmMandatoryTotpEnrollmentCommand, ConfirmMandatoryTotpEnrollmentResult> */
final readonly class ConfirmMandatoryTotpEnrollmentUseCase implements UseCase
{
    public function __construct(
        private WebTotpRecoveryRepository $state,
        private TotpSeedConfirmation $confirmation,
    ) {
    }

    public function execute(Command $command): ConfirmMandatoryTotpEnrollmentResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof ConfirmMandatoryTotpEnrollmentCommand) {
            throw new LogicException('Expected a mandatory authenticator enrollment confirmation command');
        }

        if ($command->actorId <= 0 || strlen($command->seed) !== 20) {
            throw TotpEnrollException::denied();
        }
        if (!$this->state->reserveAttempt($command->actorId)) {
            throw TotpEnrollException::invalidCode();
        }

        $step = $this->confirmation->matchingStep($command->seed, $command->code, time());
        if ($step === null) {
            throw TotpEnrollException::invalidCode();
        }

        $codes = $this->state->confirmMandatoryEnrollment(
            new TotpEnrollment($command->actorId, true, $command->seed),
            $command->primaryVerifiedAt,
            $command->seedCreatedAt,
            $step,
            $command->ipAddress,
            $command->actorSessionGeneration,
            $command->policySessionGeneration,
            $command->commitWrapper,
        );
        if ($codes === null) {
            throw TotpEnrollException::denied();
        }

        return new ConfirmMandatoryTotpEnrollmentResult($command->actorId, $codes);
    }
}
