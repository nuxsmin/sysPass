<?php

declare(strict_types=1);
/**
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

namespace SP\Domain\User\Services;

use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Common\Services\Service;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserPassService;
use SP\Domain\User\Ports\UserRepository;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class UserPass
 */
final class UserPass extends Service implements UserPassService
{
    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly UserRepository $userRepository,
        private readonly HashService $hashService
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function migrateUserPassById(int $id, string $userPass, ?UserDto $expected = null): string
    {
        $hash = $this->hashService->hashKey($userPass);
        $user = new User(
            [
                'id' => $id,
                'pass' => $hash,
                'isChangePass' => (bool)$expected?->isChangePass,
                'isChangedPass' => $expected === null || (bool)$expected->isChangedPass,
                'isMigrate' => false
            ]
        );

        if ($this->userRepository->updatePassById($user, $expected?->pass) === 0) {
            throw NoSuchItemException::info(__u('User does not exist'));
        }

        return $hash;
    }
}
