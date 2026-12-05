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

namespace SP\Domain\Auth\Providers\Database;

use Exception;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Core\Log\LoggerInterface;
use SP\Domain\Core\Log\NullLogger;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Ports\UserPassService;
use SP\Domain\User\Ports\UserService;

/**
 * Class DatabaseAuth
 */
final readonly class DatabaseAuth implements DatabaseAuthService
{
    public function __construct(
        private UserService     $userService,
        private UserPassService $userPassService,
        private HashService     $hashService,
        private LoggerInterface $logger = new NullLogger()
    ) {
    }

    /**
     * Authenticate using user's data
     *
     * @param UserLoginDto $userLoginDto
     * @return DatabaseAuthData
     */
    public function authenticate(UserLoginDto $userLoginDto): DatabaseAuthData
    {
        $authUser = $this->authUser($userLoginDto);

        $authData = new DatabaseAuthData($this->isAuthGranted(), $authUser ?: null);

        return $authUser ? $authData->success() : $authData->fail();
    }

    private function authUser(UserLoginDto $userLoginDto): UserDto|false
    {
        try {
            $userDto = UserDto::fromModel(
                $this->userService->getByLogin($userLoginDto->getLoginUser())
            );

            if ($userDto->isMigrate && $this->checkMigrateUser($userDto, $userLoginDto)) {
                $hash = $this->userPassService->migrateUserPassById(
                    $userDto->id,
                    $userLoginDto->getLoginPass(),
                    $userDto
                );

                return $userDto->mutate(['pass' => $hash, 'isMigrate' => false]);
            }

            if ($this->hashService->checkHashKey($userLoginDto->getLoginPass(), $userDto->pass)) {
                return $userDto;
            }
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
        }

        return false;
    }

    private function checkMigrateUser(UserDto $userDto, UserLoginDto $userLoginDto): bool
    {
        $passHashSha = sha1($userDto->hashSalt . $userLoginDto->getLoginPass());

        return ($userDto->pass === $passHashSha
                || $userDto->pass === md5($userLoginDto->getLoginPass())
                || hash_equals(
                    $userDto->pass,
                    crypt($userLoginDto->getLoginPass(), $userDto->hashSalt)
                )
                || $this->hashService->checkHashKey($userLoginDto->getLoginPass(), $userDto->pass));
    }

    /**
     * Indica si es requerida para acceder a la aplicación
     *
     * @return bool
     */
    public function isAuthGranted(): bool
    {
        return true;
    }
}
