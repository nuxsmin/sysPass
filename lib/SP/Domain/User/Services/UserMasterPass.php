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

namespace SP\Domain\User\Services;

use Exception;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Config\Ports\ConfigService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Dtos\UserMasterPassDto;
use SP\Domain\User\Exceptions\UserMasterPassException;
use SP\Domain\User\Models\UserMasterPassStatus;
use SP\Domain\User\Ports\UserMasterPassService;
use SP\Domain\User\Ports\UserRepository;
use function SP\__u;

/**
 * Class UserMasterPass
 */
final class UserMasterPass extends Service implements UserMasterPassService
{
//    public const SESSION_MASTERPASS_UPDATED = 'mpass_updated';

    private const PARAM_MASTER_PWD      = 'masterPwd';
    private const PARAM_LASTUPDATEMPASS = 'lastupdatempass';

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly UserRepository $userRepository,
        private readonly ConfigService  $configService,
        private readonly CryptInterface $crypt,
        private readonly MasterKeyStore $masterKeyStore,
        private readonly HashService               $hashService,
        private readonly MasterPasswordRequestLock $masterPasswordRequestLock
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * @inheritDoc
     */
    public function updateFromOldPass(
        string       $oldUserPass,
        UserLoginDto $userLoginDto,
        UserDto $userDto,
        ?callable $defer = null
    ): UserMasterPassDto {
        $response = $this->load($userLoginDto, $userDto, $oldUserPass);

        if ($response->getUserMasterPassStatus() === UserMasterPassStatus::Ok) {
            return $this->updateOnLogin($response->getClearMasterPass(), $userLoginDto, $userDto->id, $userDto, $defer);
        }

        return new UserMasterPassDto(UserMasterPassStatus::Invalid);
    }

    /**
     * @inheritDoc
     */
    public function load(
        UserLoginDto $userLoginDto,
        UserDto $userDataDto,
        ?string      $userPass = null
    ): UserMasterPassDto {
        try {
            if (empty($userDataDto->mPass)
                || empty($userDataDto->mKey)
                || empty($systemMasterPassHash = $this->configService->getByParam(self::PARAM_MASTER_PWD))
            ) {
                return new UserMasterPassDto(UserMasterPassStatus::NotSet);
            }

            if ($userDataDto->lastUpdateMPass <
                (int)$this->configService->getByParam(self::PARAM_LASTUPDATEMPASS, 0)
            ) {
                return new UserMasterPassDto(UserMasterPassStatus::Changed);
            }

            if ($userPass === null && $userDataDto->isChangedPass) {
                return new UserMasterPassDto(UserMasterPassStatus::CheckOld);
            }


            $key = $this->makeKeyForUser($userLoginDto->getLoginUser(), $userPass ?? $userLoginDto->getLoginPass());

            $userMasterPass = $this->crypt->decrypt($userDataDto->mPass, $userDataDto->mKey, $key);

            // Comprobamos el hash de la clave del usuario con la guardada
            if ($this->hashService->checkMasterKey($userMasterPass, $systemMasterPassHash)) {
                $this->masterKeyStore->set($userMasterPass);

                return new UserMasterPassDto(
                    UserMasterPassStatus::Ok,
                    $userMasterPass,
                    $userDataDto->mPass,
                    $userDataDto->mKey
                );
            }
        } catch (CryptException $e) {
            $this->eventDispatcher->notify('exception', new Event($e));

            return new UserMasterPassDto(UserMasterPassStatus::CheckOld);
        } catch (Exception $e) {
            throw ServiceException::from($e);
        }

        return new UserMasterPassDto(UserMasterPassStatus::Invalid);
    }

    /**
     * Obtener una clave de cifrado basada en la clave del usuario y un salt.
     *
     * @return string con la clave de cifrado
     */
    private function makeKeyForUser(string $userLogin, string $userPass): string
    {
        return trim($userPass . $userLogin . $this->config->getConfigData()->getPasswordSalt());
    }

    /**
     * @inheritDoc
     */
    public function updateOnLogin(
        string $userMasterPass,
        UserLoginDto $userLoginDto,
        int $userId,
        ?UserDto $expected = null,
        ?callable $defer = null
    ): UserMasterPassDto {
        try {
            try {
                $systemMasterPassHash = $this->configService->getByParam(self::PARAM_MASTER_PWD);
            } catch (NoSuchItemException $e) {
                throw ServiceException::error('Master password hash is missing. Follow the documented recovery procedure.');
            }

            if (empty($systemMasterPassHash)) {
                throw ServiceException::error('Master password hash is missing. Follow the documented recovery procedure.');
            }

            if ($this->hashService->checkMasterKey($userMasterPass, $systemMasterPassHash)) {
                $response = $this->create(
                    $userMasterPass,
                    $userLoginDto->getLoginUser(),
                    $userLoginDto->getLoginPass()
                );

                // Capture only the encrypted wrapper and the expected row version.
                $pass = $response->getCryptMasterPass();
                $key = $response->getCryptSecuredKey();
                $persist = fn() => $this->persistWrapper($userId, $pass, $key, $expected);
                if ($defer === null) {
                    $persist();
                } else {
                    $defer($persist, ['pass' => $pass, 'key' => $key]);
                }

                $this->masterKeyStore->set($userMasterPass);

                return $response;
            }

            return new UserMasterPassDto(UserMasterPassStatus::Invalid);
        } catch (ServiceException|UserMasterPassException $e) {
            throw $e;
        } catch (Exception $e) {
            throw ServiceException::from($e);
        }
    }

    public function persistPreparedWrapper(UserDto $expected, string $pass, string $key): void
    {
        $this->persistWrapper($expected->id, $pass, $key, $expected);
    }

    private function persistWrapper(int $userId, string $pass, string $key, ?UserDto $expected): void
    {
        if ($this->userRepository->updateMasterPassById($userId, $pass, $key, $expected) !== 1) {
            throw UserMasterPassException::wrapperConflict();
        }
    }

    /**
     * @inheritDoc
     */
    public function create(string $masterPass, string $userLogin, string $userPass): UserMasterPassDto
    {
        if ($this->config->getConfigData()->isInstalled() || $this->masterPasswordRequestLock->isActive()) {
            $this->masterPasswordRequestLock->assertCurrentMasterPassword($masterPass);
        }
        $key = $this->makeKeyForUser($userLogin, $userPass);

        try {
            $securedKey = $this->crypt->makeSecuredKey($key);

            if (strlen($securedKey) > 1000) {
                throw ServiceException::error(__u('Internal error'), null, Service::STATUS_INTERNAL_ERROR);
            }

            $encryptedMasterPass = $this->crypt->encrypt($masterPass, $securedKey, $key);

            if (strlen($encryptedMasterPass) > 1000) {
                throw ServiceException::error(__u('Internal error'), null, Service::STATUS_INTERNAL_ERROR);
            }

            return new UserMasterPassDto(UserMasterPassStatus::Ok, $masterPass, $encryptedMasterPass, $securedKey);
        } catch (CryptException $e) {
            throw ServiceException::from($e);
        }
    }
}
