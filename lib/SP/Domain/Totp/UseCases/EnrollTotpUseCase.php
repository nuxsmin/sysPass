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
use SP\Domain\Totp\Exceptions\TotpEnrollException;
use SP\Domain\Totp\Ports\TotpSeedConfirmation;
use SP\Domain\Totp\Ports\TotpSelfEnrollment;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpResult;

/** @implements UseCase<EnrollTotpCommand, EnrollTotpResult> */
final readonly class EnrollTotpUseCase implements UseCase
{
    public function __construct(
        private TotpSelfEnrollment $enrollments,
        private WebTotpRecoveryRepository $state,
        private TotpSeedConfirmation $confirmation,
    ) {
    }

    public function execute(Command $command): EnrollTotpResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof EnrollTotpCommand) {
            throw new LogicException('Expected an authenticator enrollment command');
        }

        if ($command->actorId <= 0 || strlen($command->seed) !== 20 || $command->credentialRevision === '') {
            throw TotpEnrollException::denied();
        }
        if (!$this->state->reserveAttempt($command->actorId)) {
            throw TotpEnrollException::invalidCode();
        }

        $step = $this->confirmation->matchingStep($command->seed, $command->code, time());
        if ($step === null) {
            throw TotpEnrollException::invalidCode();
        }

        $codes = $this->enrollments->enroll($command, $step);
        if ($codes === null) {
            throw TotpEnrollException::denied();
        }

        return new EnrollTotpResult($command->actorId, $codes);
    }
}
