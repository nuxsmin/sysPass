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
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\LoginAuthHandlerService;
use SP\Domain\Auth\Ports\LoginMasterPassService;
use SP\Domain\Auth\Ports\LoginService;
use SP\Domain\Auth\Ports\LoginUserService;
use SP\Domain\Auth\Providers\AuthProviderService;
use SP\Domain\Auth\Providers\AuthResult;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Exceptions\UserMasterPassException;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class Login
 */
final class Login extends LoginBase implements LoginService
{
    private UserLoginDto $userLoginDto;
    private ?AuthType $authenticatedBy = null;
    private ?int $externalUserId = null;
    private ?string $authenticatedLdapDn = null;
    private ?string $authenticatedDirectoryId = null;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        TrackService                             $trackService,
        RequestService $request,
        private readonly AuthProviderService     $authProviderService,
        private readonly LanguageInterface       $language,
        private readonly UserService             $userService,
        private readonly LoginUserService        $loginUserService,
        private readonly LoginMasterPassService  $loginMasterPassService,
        private readonly UserProfileService      $userProfileService,
        private readonly LoginAuthHandlerService $loginAuthHandlerService
    ) {
        parent::__construct($config, $eventDispatcher, $context, $trackService, $request);

        $this->userLoginDto = new UserLoginDto();
    }

    /**
     * @inheritDoc
     *
     * @return LoginResponseDto
     * @throws AuthException
     */
    public function doLogin(?string $from = null, ?callable $afterPrimary = null): LoginResponseDto
    {
        try {
            $user = $this->request->analyzeString('user');
            $pass = $this->request->analyzeEncrypted('pass');

            $config = $this->config->getConfigData();
            if (!$user && !$pass && $config->isAuthBasicEnabled() && $config->isAuthBasicAutoLoginEnabled()) {
                $user = $this->request->getServer('PHP_AUTH_USER') ?: $this->request->getServer('REMOTE_USER');
                $pass = $this->request->getServer('PHP_AUTH_PW');
                $suffix = '@' . $config->getAuthBasicDomain();
                if (str_ends_with($user, $suffix)) {
                    $user = substr($user, 0, -strlen($suffix));
                }
            }

            if (empty($user) || empty($pass)) {
                $this->addTracking();

                throw AuthException::info(__u('Wrong login'), __FUNCTION__, LoginStatus::INVALID_LOGIN->value);
            }

            $this->userLoginDto->setLoginUser($user);
            $this->userLoginDto->setLoginPass($pass);

            $this->checkTracking();

            $userDataDto = $this->authProviderService->doAuth($this->userLoginDto, [$this, 'handleAuthResponse']);

            if (in_array($this->authenticatedBy, [AuthType::Ldap, AuthType::Browser], true)) {
                $userDataDto ??= UserDto::fromModel(
                    $this->userService->getByLogin($this->userLoginDto->getLoginUser())
                );
                if ($userDataDto->id !== $this->externalUserId
                    || ($this->authenticatedBy === AuthType::Ldap
                        && !Hash::checkHashKey($pass, $userDataDto->pass ?? ''))
                ) {
                    throw AuthException::info(__u('Wrong login'));
                }
            }

            if ($userDataDto === null || $userDataDto->id === null) {
                throw ServiceException::error(
                    __u('Internal error'),
                    __u('Authoritative provider didn\'t return the user\'s data')
                );
            }

            $checkUser = $this->loginUserService->checkUser($userDataDto);

            if ($checkUser->getStatus() !== LoginStatus::PASS) {
                return $checkUser;
            }

            $loadKey = function (?callable $defer = null) use ($userDataDto): void {
                $this->loginMasterPassService->loadMasterPass($this->userLoginDto, $userDataDto, $defer);
            };
            $loadUser = function () use ($userDataDto, $from): LoginResponseDto {
                return $this->establishUserSession($userDataDto, $from);
            };

            if ($afterPrimary !== null) {
                $provider = $this->authenticatedBy ?? throw AuthException::error(__u('Unknown authentication provider'));

                $principal = $this->userLoginDto->getLoginUser();
                $ldapIdentity = $provider === AuthType::Ldap && $this->authenticatedLdapDn !== null
                    && $this->authenticatedDirectoryId !== null && $principal !== null
                    ? ['login' => $principal, 'dn' => $this->authenticatedLdapDn, 'directoryId' => $this->authenticatedDirectoryId]
                    : null;

                return $afterPrimary($userDataDto->id, $provider, $loadKey, $loadUser, $userDataDto, $ldapIdentity);
            }

            $loadKey();
            $response = $loadUser();
            $this->context->setAuthCompleted(true);

            return $response;
        } catch (ServiceException|UserMasterPassException|ConstraintException|QueryException|NoSuchItemException $e) {
            throw AuthException::from($e);
        } finally {
            $this->userLoginDto = new UserLoginDto();
            $this->authenticatedBy = null;
            $this->externalUserId = null;
            $this->authenticatedLdapDn = null;
            $this->authenticatedDirectoryId = null;
        }
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function establishUserSession(UserDto $userDataDto, ?string $from = null, bool $updateLastLogin = true): LoginResponseDto
    {
        $this->setUserSession($userDataDto, $updateLastLogin);
        $this->loadUserPreferences();

        return new LoginResponseDto(LoginStatus::OK, $this->getUriForRoute($from ?? 'index'));
    }

    private function setUserSession(UserDto $userDataDto, bool $updateLastLogin): void
    {
        try {
            if ($updateLastLogin) {
                $this->userService->updateLastLoginById($userDataDto->id);
            }

            if ($userDataDto->preferences === null) {
                $userDataDto = $userDataDto->mutate(['preferences' => new UserPreferences()]);
            }

//        if ($this->context->getTrasientKey(UserMasterPass::SESSION_MASTERPASS_UPDATED)) {
//            $this->context->setTrasientKey('user_master_pass_last_update', time());
//        }

            $this->context->setUserData($userDataDto);
            $this->context->setUserProfile(
                $this->userProfileService
                    ->getById($userDataDto->userProfileId)
                    ->hydrate(ProfileData::class)
            );
            $locale = $userDataDto->preferences?->getLang();
            if ($locale !== null && $locale !== '') {
                $this->context->setLocale($locale);
            }

            $this->eventDispatcher->notify(
                'login.session.load',
                new Event($this, EventMessage::build()->addDetail(__u('User'), $userDataDto->login))
            );
        } catch (ConstraintException|NoSuchItemException|QueryException $e) {
            throw ServiceException::from($e);
        }
    }

    private function loadUserPreferences(): void
    {
        $this->language->setLanguage(true);
        $this->eventDispatcher->notify('login.preferences.load', new Event($this));
    }

    /**
     * @inheritDoc
     *
     * @throws AuthException
     */
    public function handleAuthResponse(AuthResult $authResult): void
    {
        $authType = $authResult->getAuthType()->value;

        if (method_exists($this->loginAuthHandlerService, $authType)) {
            $authData = $authResult->getAuthData();

            $userId = $this->loginAuthHandlerService->{$authType}($authData, $this->userLoginDto);

            if ($authData->isOk() && $authData->isAuthoritative()) {
                $this->authenticatedBy = $authResult->getAuthType();
                $this->externalUserId = $userId;
                if ($authData instanceof \SP\Domain\Auth\Providers\Ldap\LdapAuthData) {
                    $this->authenticatedLdapDn = $authData->getDn();
                    $this->authenticatedDirectoryId = $authData->getDirectoryId();
                }
            }
        }
    }
}
