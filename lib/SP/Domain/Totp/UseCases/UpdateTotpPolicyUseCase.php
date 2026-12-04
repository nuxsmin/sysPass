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
use SP\Domain\Totp\Exceptions\TotpPolicyException;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult;

/** @implements UseCase<UpdateTotpPolicyCommand, UpdateTotpPolicyResult> */
final readonly class UpdateTotpPolicyUseCase implements UseCase
{
    public function __construct(private TotpPolicyRepository $policy)
    {
    }

    public function execute(Command $command): UpdateTotpPolicyResult
    {
        // @phpstan-ignore instanceof.alwaysTrue (The public Command signature also accepts other command types.)
        if (!$command instanceof UpdateTotpPolicyCommand) {
            throw new LogicException('Expected a TOTP policy update command');
        }

        if ($command->actorId <= 0 || !$command->actorIsAdminApp) {
            throw TotpPolicyException::denied();
        }

        $current = $this->policy->current();
        if ($current->mandatory === $command->mandatory) {
            return new UpdateTotpPolicyResult($current, false);
        }

        if ($command->mandatory && $command->maintenanceActive) {
            throw TotpPolicyException::maintenanceActive();
        }

        return $this->policy->updatePolicy($command);
    }
}
