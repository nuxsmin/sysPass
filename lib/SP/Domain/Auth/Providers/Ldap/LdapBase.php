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

use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Exceptions\LdapException;

use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Log\LoggerInterface;
use SP\Domain\Core\Log\NullLogger;

use function SP\__u;

/**
 * Class LdapBase
 */
abstract class LdapBase implements LdapService
{
    protected readonly string $server;

    public function __construct(
        protected readonly LdapConnectionHandler $ldapConnection,
        protected readonly LdapActionsService    $ldapActions,
        protected readonly LdapParams               $ldapParams,
        protected readonly EventDispatcherInterface $eventDispatcher,
        protected readonly LoggerInterface          $logger = new NullLogger()
    ) {
        $this->server = $this->pickServer();
    }

    abstract protected function pickServer(): string;

    /**
     * @param EventDispatcherInterface $eventDispatcher
     * @param LdapConnectionHandler $ldapConnection
     * @param LdapActionsService $ldapActions
     * @param LdapParams $ldapParams
     * @return LdapService
     * @throws LdapException
     */
    public static function factory(
        EventDispatcherInterface $eventDispatcher,
        LdapConnectionHandler $ldapConnection,
        LdapActionsService    $ldapActions,
        LdapParams            $ldapParams,
        ?LoggerInterface      $logger = null
    ): LdapService {
        $ldapConnection->connect($ldapParams);

        $logger ??= new NullLogger();

        return match ($ldapParams->getType()) {
            LdapTypeEnum::STD => new LdapStd(
                $ldapConnection,
                $ldapActions,
                $ldapParams,
                $eventDispatcher,
                $logger
            ),
            LdapTypeEnum::ADS => new LdapMsAds(
                $ldapConnection,
                $ldapActions,
                $ldapParams,
                $eventDispatcher,
                $logger
            ),
            default => throw LdapException::warning(__u('Not implemented')),
        };
    }

    /**
     * @throws LdapException
     */
    public function connect(?string $bindDn = null, ?string $bindPass = null): void
    {
        $this->ldapConnection->connect($this->ldapParams, $bindDn, $bindPass);
    }

    public function actions(): LdapActionsService
    {
        return $this->ldapActions;
    }

    public function getServer(): string
    {
        return $this->server;
    }

    /**
     * @return string
     */
    protected function getGroupFromParams(): string
    {
        $group = $this->ldapParams->getGroup();

        if ($group === null) {
            return '';
        }

        if (stripos($group, 'cn=') === 0) {
            return LdapUtil::getGroupName($group) ?: '';
        }

        return $group;
    }

    /**
     * @return string
     * @throws LdapException
     */
    protected function getGroupDn(): string
    {
        $group = $this->ldapParams->getGroup() ?? '*';

        if (stripos($group, 'cn=') === 0) {
            return $group;
        }

        $groupDns = $this->ldapActions->searchGroupsDn(
            $group,
            $this->getGroupObjectFilter(),
            $this->ldapParams->getSearchBase()
        );

        if (count(array_unique($groupDns)) > 1) {
            throw LdapException::error(
                __u('LDAP group name is ambiguous. Use a search base or group filter that identifies one group.')
            );
        }

        return $groupDns[0] ?? '';
    }
}
