<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Auth\Services;

use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\CurrentPasswordVerification;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Ports\UserService;

final readonly class VerifyCurrentPassword implements CurrentPasswordVerification
{
    public function __construct(
        private UserService $users,
        private HashService $hash,
        private TrackService $tracking,
        private ?LdapAuthService $ldap,
    ) {
    }

    public function verify(int $actorId, #[\SensitiveParameter] string $password): ?string
    {
        $track = $this->tracking->buildTrackRequest(Login::class);
        if ($this->tracking->checkTracking($track, delay: false)) {
            return null;
        }

        $user = UserDto::fromModel($this->users->getById($actorId));
        if ($password === '' || $password === '0'
            || str_contains($password, "\0") || $user->id !== $actorId || $user->isDisabled || $user->isChangePass
            || $user->login === null || $user->pass === null || $user->pass === ''
            || !$this->hash->checkHashKey($password, $user->pass)
            || !$this->directoryAllows($user->login, $password)
        ) {
            $this->tracking->add($track);

            return null;
        }

        return $user->pass;
    }

    private function directoryAllows(string $login, #[\SensitiveParameter] string $password): bool
    {
        if ($this->ldap === null) {
            return true;
        }

        $credentials = new UserLoginDto();
        $credentials->setLoginUser($login);
        $credentials->setLoginPass($password);
        $result = $this->ldap->authenticate($credentials);

        return $result->isOk() || !$result->isAuthoritative();
    }
}
