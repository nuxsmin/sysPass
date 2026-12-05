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

namespace SP\Domain\User\Ports;

use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Dtos\UserMasterPassDto;
use SP\Domain\User\Exceptions\UserMasterPassException;

/**
 * Class UserPassService
 *
 * @package SP\Domain\User\Services
 */
interface UserMasterPassService
{
    /** @throws UserMasterPassException */
    public function persistPreparedWrapper(UserDto $expected, string $pass, string $key): void;

    /**
     * Update the current user's master password with the previous user's login password
     *
     * @throws ServiceException
     * @throws UserMasterPassException
     */
    public function updateFromOldPass(
        string       $oldUserPass,
        UserLoginDto $userLoginDto,
        UserDto $userDto,
        ?callable $defer = null
    ): UserMasterPassDto;

    /**
     * Load the user's master password
     *
     * @throws ServiceException
     */
    public function load(
        UserLoginDto $userLoginDto,
        UserDto $userDataDto,
        ?string      $userPass = null
    ): UserMasterPassDto;

    /**
     * Update the user's master pass on log in.
     * It requires the user's login data to build a secure key to store the master password
     *
     * @param string $userMasterPass
     * @param UserLoginDto $userLoginDto
     * @param int $userId
     * @return UserMasterPassDto
     * @throws ServiceException
     * @throws UserMasterPassException
     */
    public function updateOnLogin(
        string $userMasterPass,
        UserLoginDto $userLoginDto,
        int $userId,
        ?UserDto $expected = null,
        ?callable $defer = null
    ): UserMasterPassDto;

    /**
     * Update the user's master password in the database
     *
     * @param string $masterPass
     * @param string $userLogin
     * @param string $userPass
     * @return UserMasterPassDto
     * @throws ServiceException
     */
    public function create(string $masterPass, string $userLogin, string $userPass): UserMasterPassDto;
}
