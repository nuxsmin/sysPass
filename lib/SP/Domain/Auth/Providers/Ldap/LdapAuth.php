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

namespace SP\Domain\Auth\Providers\Ldap;

use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Auth\Models\AttributeCollection;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Log\LoggerInterface;
use SP\Domain\Core\Log\NullLogger;

use function SP\__u;

/**
 * Class LdapBase
 *
 * @implements LdapService<LdapAuthData>
 */
final readonly class LdapAuth implements LdapAuthService
{
    /**
     * LdapBase constructor.
     *
     * @param LdapService $ldap
     * @param EventDispatcherInterface $eventDispatcher
     * @param ConfigDataInterface $configData
     */
    public function __construct(
        private LdapService              $ldap,
        private EventDispatcherInterface $eventDispatcher,
        private ConfigDataInterface      $configData,
        private LoggerInterface          $logger = new NullLogger()
    ) {
    }

    /**
     * Authenticate using user's data
     *
     * @param UserLoginDto $userLoginDto
     * @return LdapAuthData
     */
    public function authenticate(UserLoginDto $userLoginDto): LdapAuthData
    {
        $ldapAuthData = new LdapAuthData($this->isAuthGranted());

        try {
            $ldapAuthData->setServer($this->ldap->getServer());

            $this->ldap->connect();

            $this->getAttributes($userLoginDto->getLoginUser(), $ldapAuthData);

            // Comprobamos si la cuenta está bloqueada o expirada
            if ($ldapAuthData->getExpire() > 0) {
                $ldapAuthData->setStatusCode(LdapAuthService::ACCOUNT_EXPIRED);

                return $ldapAuthData->fail();
            } elseif (!$ldapAuthData->isInGroup()) {
                $ldapAuthData->setStatusCode(LdapAuthService::ACCOUNT_NO_GROUPS);

                return $ldapAuthData->fail();
            }

            $dn = $ldapAuthData->getDn();
            if ($dn === null || $dn === '') {
                throw LdapException::directoryIdentityChanged();
            }
            $this->ldap->connect($dn, $userLoginDto->getLoginPass());
            if ($ldapAuthData->getDirectoryId() !== null) {
                $this->ldap->connect();
                $current = $this->ldap->actions()->getAttributesByDn($dn);
                if ($current->get('dn') !== $dn
                    || $this->readDirectoryId($current) !== $ldapAuthData->getDirectoryId()
                ) {
                    throw LdapException::directoryIdentityChanged();
                }
            }

            return $ldapAuthData->success();
        } catch (LdapException $e) {
            $this->logger->error($e->getMessage());

            $ldapAuthData->setStatusCode($e->getCode());
        }

        return $ldapAuthData->fail();
    }

    /**
     * Indica si es requerida para acceder a la aplicación
     *
     * @return bool
     */
    public function isAuthGranted(): bool
    {
        return !$this->configData->isLdapDatabaseEnabled();
    }

    public function isEligible(string $login, string $expectedDn, string $expectedDirectoryId): bool
    {
        if ($expectedDn === '' || $expectedDirectoryId === '') {
            return false;
        }

        try {
            $this->ldap->connect();
            $account = new LdapAuthData($this->isAuthGranted());
            $attributes = $this->getAttributes($login, $account, $expectedDn);

            return $account->getDn() === $expectedDn
                && $account->getDirectoryId() === $expectedDirectoryId
                && $account->getExpire() === 0 && $account->isInGroup()
                && (!$this->isActiveDirectory() || $this->hasCurrentAdStatus($attributes));
        } catch (LdapException) {
            return false;
        }
    }

    private function isActiveDirectory(): bool
    {
        return $this->configData->getLdapType() === LdapTypeEnum::ADS->value;
    }

    private function hasCurrentAdStatus(AttributeCollection $attributes): bool
    {
        $control = $attributes->get('accountControl');
        $computed = $attributes->get('computedAccountControl');
        $lockout = $attributes->get('expire');
        $expires = $attributes->get('accountExpires');
        if (!self::isUnsignedDecimal($control) || !self::isUnsignedDecimal($expires)) {
            return false;
        }
        // The eligibility check already evaluated lockout. Here we require readable status.
        if (!self::isUnsignedDecimal($computed ?? $lockout)) {
            return false;
        }

        $expires = ltrim((string)$expires, '0');
        $neverExpires = '9223372036854775807';
        if ($expires === '' || $expires === $neverExpires) {
            return true;
        }
        if (strlen($expires) > 19 || (strlen($expires) === 19 && strcmp($expires, $neverExpires) > 0)) {
            return false;
        }

        $nowFileTime = (time() + 11644473600) * 10000000;

        return (int)$expires > $nowFileTime;
    }

    private static function isUnsignedDecimal(mixed $value): bool
    {
        return (is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value));
    }

    private function readDirectoryId(AttributeCollection $attributes): ?string
    {
        $ad = $this->isActiveDirectory();
        $directoryId = $attributes->get($ad ? 'objectGuid' : 'entryUuid');
        $pattern = $ad ? '/\A[a-f0-9]{32}\z/i' : '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i';

        return is_string($directoryId) && preg_match($pattern, $directoryId) === 1 ? strtolower($directoryId) : null;
    }

    /**
     * Obtener los atributos del usuario.
     *
     * @param string $userLogin
     * @param LdapAuthData $ldapAuthData
     * @param string|null $dn
     * @return AttributeCollection
     * @throws LdapException
     */
    private function getAttributes(string $userLogin, LdapAuthData $ldapAuthData, ?string $dn = null): AttributeCollection
    {
        $filter = $this->ldap->getUserDnFilter($userLogin);
        $attributes = $this->ldap->actions()->getAttributes($filter, $dn);

        if ($attributes->count() === 0) {
            $this->eventDispatcher->notify(
                'ldap.getAttributes',
                new Event(
                    $this,
                    EventMessage::build()
                                ->addDescription(__u('Error while searching the user on LDAP'))
                                ->addDetail(
                                    'LDAP FILTER',
                                    $filter
                                )
                )
            );

            throw LdapException::error(
                __u('Error while searching the user on LDAP'),
                null,
                LdapCodeEnum::NO_SUCH_OBJECT->value
            );
        }

        if (!empty($attributes->get('fullname'))) {
            $ldapAuthData->setName($attributes->get('fullname'));
        } else {
            $name = trim(
                sprintf('%s %s', $attributes->get('name', ''), $attributes->get('sn', ''))
            );

            $ldapAuthData->setName($name);
        }

        $mail = $attributes->get('mail');

        if ($mail !== null) {
            $ldapAuthData->setEmail(is_array($mail) ? $mail[0] : $mail);
        }

        $ldapAuthData->setDn($attributes->get('dn'));
        $directoryId = $this->readDirectoryId($attributes);
        if ($directoryId !== null) {
            $ldapAuthData->setDirectoryId($directoryId);
        }

        // AD can retain lockoutTime after the effective lockout has ended.
        $computed = $this->isActiveDirectory() ? $attributes->get('computedAccountControl') : null;
        $lockout = $computed ?? $attributes->get('expire', 0);
        $control = $attributes->get('accountControl', 0);
        if (!self::isUnsignedDecimal($lockout) || !self::isUnsignedDecimal($control)) {
            throw LdapException::invalidAccountStatus();
        }
        $expire = $computed === null ? (int)$lockout : ((int)$computed & 16);
        $ldapAuthData->setExpire(((int)$control & 2) !== 0 ? 1 : $expire);
        $ldapAuthData->setInGroup(
            $this->ldap->isUserInGroup(
                $attributes['dn'],
                $userLogin,
                (array)$attributes->get('group')
            )
        );

        return $attributes;
    }
}
