<?php

declare(strict_types=1);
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

use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Http\Ports\RequestService;

final class LdapRequest
{
    public static function read(RequestService $request): array
    {
        return [
            'server' => $request->analyzeUnsafeString('ldap_server'),
            'type' => $request->analyzeInt('ldap_server_type'),
            'bindUser' => $request->analyzeUnsafeString('ldap_binduser'),
            'bindPass' => $request->analyzeEncrypted('ldap_bindpass'),
            'searchBase' => $request->analyzeUnsafeString('ldap_base'),
            'group' => $request->analyzeUnsafeString('ldap_group'),
            'tlsEnabled' => $request->analyzeBool('ldap_tls_enabled', false),
            'filterUserObject' => $request->analyzeUnsafeString('ldap_filter_user_object'),
            'filterGroupObject' => $request->analyzeUnsafeString('ldap_filter_group_object'),
            'filterUserAttributes' => $request->analyzeArray(
                'ldap_filter_user_attributes',
                LdapParams::normalizeAttributes(...)
            ),
            'filterGroupAttributes' => $request->analyzeArray(
                'ldap_filter_group_attributes',
                LdapParams::normalizeAttributes(...)
            ),
        ];
    }
}
