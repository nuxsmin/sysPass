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

namespace SP\Modules\Web\Controllers\ConfigLdap;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Modules\Web\Controllers\ConfigSaveControllerBase;

use function SP\__u;

/**
 * Class ConfigLdapController
 *
 * @package SP\Modules\Web\Controllers
 */
final class SaveController extends ConfigSaveControllerBase
{
    /**
     * @throws ValidationException
     * @throws SPException
     */
    #[Action(ResponseType::JSON)]
    public function saveAction(): ActionResponse
    {
        $eventMessage = EventMessage::build();
        $configData = $this->config->getConfigData();

        $ldapEnabled = $this->request->analyzeBool('ldap_enabled', false);
        $wasLdapEnabled = $configData->isLdapEnabled();

        // The server input is always submitted by the full settings form, even when it is empty.
        if ($ldapEnabled || $this->request->hasParam('ldap_server')) {
            $fields = LdapRequest::read($this->request);
            $ldapDefaultGroup = $this->request->analyzeInt('ldap_defaultgroup');
            $ldapDefaultProfile = $this->request->analyzeInt('ldap_defaultprofile');

            if ($ldapEnabled) {
                if (empty($fields['type'])
                    || ($this->request->hasParam('ldap_defaultgroup') && empty($ldapDefaultGroup))
                    || ($this->request->hasParam('ldap_defaultprofile') && empty($ldapDefaultProfile))
                ) {
                    throw ValidationException::error(__u('Missing LDAP parameters'));
                }

                $fields['type'] = LdapParams::fromArray($fields)->getType()->value;
            }

            $configData->setLdapType($fields['type']);
            $configData->setLdapTlsEnabled($fields['tlsEnabled']);
            $configData->setLdapServer($fields['server']);
            $configData->setLdapBase($fields['searchBase']);
            $configData->setLdapGroup($fields['group']);
            $configData->setLdapDefaultGroup($ldapDefaultGroup);
            $configData->setLdapDefaultProfile($ldapDefaultProfile);
            $configData->setLdapBindUser($fields['bindUser']);
            $configData->setLdapFilterUserAttributes($fields['filterUserAttributes']);
            $configData->setLdapFilterGroupAttributes($fields['filterGroupAttributes']);

            if ($this->request->hasParam('ldap_database_enabled')) {
                $configData->setLdapDatabaseEnabled($this->request->analyzeBool('ldap_database_enabled'));
            }

            if ($fields['bindPass'] !== null && $fields['bindPass'] !== '***') {
                $configData->setLdapBindPass($fields['bindPass']);
            }

            $userFilter = $fields['filterUserObject'];
            $groupFilter = $fields['filterGroupObject'];
        } else {
            $savedUserFilter = $configData->getLdapFilterUserObject();
            $savedGroupFilter = $configData->getLdapFilterGroupObject();
            $userFilter = $this->request->analyzeUnsafeString('ldap_filter_user_object', $savedUserFilter);
            $groupFilter = $this->request->analyzeUnsafeString('ldap_filter_group_object', $savedGroupFilter);

            if (!$wasLdapEnabled
                && ($userFilter ?? '') === ($savedUserFilter ?? '')
                && ($groupFilter ?? '') === ($savedGroupFilter ?? '')
            ) {
                return ActionResponse::ok(__u('No changes'));
            }
        }

        if ($wasLdapEnabled && !$ldapEnabled) {
            $eventMessage->addDescription(__u('LDAP disabled'));
        }

        $configData->setLdapEnabled($ldapEnabled);
        $configData->setLdapFilterUserObject($userFilter);
        $configData->setLdapFilterGroupObject($groupFilter);

        return $this->saveConfig(
            $configData,
            $this->config,
            function () use ($eventMessage) {
                $this->eventDispatcher->notify('save.config.ldap', new Event($this, $eventMessage));
            }
        );
    }

    /**
     * @throws SPException
     * @throws SessionTimeout
     * @throws UnauthorizedPageException
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_LDAP);

        $this->extensionChecker->checkLdap(true);
    }
}
