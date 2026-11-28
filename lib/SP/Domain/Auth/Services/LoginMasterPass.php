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

namespace SP\Domain\Auth\Services;

use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\LoginMasterPassService;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Ports\UserMasterPassService;
use SP\Domain\User\Models\UserMasterPassStatus;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class LoginMasterPass
 */
final class LoginMasterPass extends LoginBase implements LoginMasterPassService
{
    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        TrackService                                $trackService,
        RequestService $request,
        private readonly UserMasterPassService      $userMasterPassService,
        private readonly TemporaryMasterPassService $temporaryMasterPassService,
    ) {
        parent::__construct($config, $eventDispatcher, $context, $trackService, $request);
    }

    /**
     * @inheritDoc
     */
    public function loadMasterPass(UserLoginDto $userLoginDto, UserDto $userDto): void
    {
        $masterPass = $this->request->analyzeEncrypted('mpass');
        $oldPass = $this->request->analyzeEncrypted('oldpass');

        if ($masterPass && $oldPass) {
            throw AuthException::info(
                __u('Enter either your previous password or your Master Password, not both'),
                null,
                LoginStatus::OLD_PASS_REQUIRED->value
            );
        }

        if ($masterPass) {
            if ($this->request->analyzeString('masterpass_type', 'temporary') !== 'master') {
                $this->loadTemporary($masterPass, $userLoginDto, $userDto->id);
            } else {
                $result = $this->userMasterPassService->updateOnLogin($masterPass, $userLoginDto, $userDto->id);
                if ($result->getUserMasterPassStatus() !== UserMasterPassStatus::Ok) {
                    $this->eventDispatcher->notify(
                        'login.masterPass',
                        new Event($this, EventMessage::build()->addDescription(__u('Wrong master password')))
                    );
                    $this->addTracking();
                    throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
                }
                $this->eventDispatcher->notify(
                    'login.masterPass',
                    new Event($this, EventMessage::build()->addDescription(__u('Master password updated')))
                );
            }
        } elseif ($oldPass) {
            $this->loadUsingOld($oldPass, $userLoginDto, $userDto);
        } else {
            $this->loadCurrent($userLoginDto, $userDto);
        }
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadTemporary(string $key, UserLoginDto $userLoginDto, int $userId): void
    {
        try {
            if (!$this->temporaryMasterPassService->checkKey($key)) {
                $this->eventDispatcher->notify(
                    'login.masterPass',
                    new Event($this, EventMessage::build()->addDescription(__u('Wrong master password')))
                );

                $this->addTracking();

                throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
            }

            $this->eventDispatcher->notify(
                'login.masterPass.temporary',
                new Event($this, EventMessage::build()->addDescription(__u('Using temporary password')))
            );

            $userMasterPassDto = $this->userMasterPassService->updateOnLogin(
                $this->temporaryMasterPassService->getUsingKey($key),
                $userLoginDto,
                $userId
            );

            if ($userMasterPassDto->getUserMasterPassStatus() !== UserMasterPassStatus::Ok) {
                $this->eventDispatcher->notify(
                    'login.masterPass',
                    new Event($this, EventMessage::build()->addDescription(__u('Wrong master password')))
                );

                $this->addTracking();

                throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
            }

            $this->eventDispatcher->notify(
                'login.masterPass',
                new Event($this, EventMessage::build()->addDescription(__u('Master password updated')))
            );
        } catch (NoSuchItemException|CryptException $e) {
            throw ServiceException::error('Internal error', __FUNCTION__, Service::STATUS_INTERNAL_ERROR, $e);
        }
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadUsingOld(string $oldPass, UserLoginDto $userLoginDto, UserDto $userDataDto): void
    {
        $userMasterPassDto = $this->userMasterPassService->updateFromOldPass($oldPass, $userLoginDto, $userDataDto);

        if ($userMasterPassDto->getUserMasterPassStatus() !== UserMasterPassStatus::Ok) {
            $this->eventDispatcher->notify(
                'login.masterPass',
                new Event($this, EventMessage::build()->addDescription(__u('Wrong master password')))
            );

            $this->addTracking();

            throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
        }

        $this->eventDispatcher->notify(
            'login.masterPass',
            new Event($this, EventMessage::build()->addDescription(__u('Master password updated')))
        );
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadCurrent(UserLoginDto $userLoginDto, UserDto $userDataDto): void
    {
        switch ($this->userMasterPassService->load($userLoginDto, $userDataDto)->getUserMasterPassStatus()) {
            case UserMasterPassStatus::CheckOld:
                throw AuthException::info(
                    __u('Your previous password is needed'),
                    null,
                    LoginStatus::OLD_PASS_REQUIRED->value
                );
            case UserMasterPassStatus::NotSet:
            case UserMasterPassStatus::Changed:
            case UserMasterPassStatus::Invalid:
                $this->addTracking();

                throw AuthException::info(
                    __u('The Master Password either is not saved or is wrong'),
                    null,
                    LoginStatus::INVALID_MASTER_PASS->value
                );
            case UserMasterPassStatus::Ok:
                $this->eventDispatcher->notify(
                    'login.masterPass',
                    new Event($this, EventMessage::build()->addDescription(__u('Master password loaded')))
                );
                break;
        }
    }
}
