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

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

/** @var SpConfigKit $ui */
$ui = require __DIR__ . '/config-kit.inc';
$backId = 'btnBack-ldap';

$ui->rootStart('config-ldap');

if (!$_getvar('ldapIsAvailable')) {
    $ui->notice('warning', [
        sprintf(__('The \'%s\' extension is unavailable'), 'ldap'),
        __('This extension is needed to connect to the LDAP server'),
    ]);
}
?>
<form method="post" name="frmLdap" id="frmLdap" class="form-action sp-cfg-form"
      data-onsubmit="config/save"
      data-action-route="configLdap/save"
      data-hash="">

    <?php
    $ui->sectionStart('ldap-config', __('Configuration'), null, 'business');

    $ui->toggle([
        'id' => 'ldap_enabled',
        'label' => __('Enable LDAP'),
        'description' => [
            __('Enables authentication against an LDAP server.'),
            __('This method will use MySQL as fallback.'),
        ],
        'checked' => $configData->isLdapEnabled(),
    ]);

    $ui->dependentsStart('ldap_enabled', __('Enable LDAP'));

    $ui->toggle([
        'id' => 'ldap_tls_enabled',
        'label' => 'TLS',
        'description' => __('Enables the connection over TLS'),
        'checked' => $configData->isLdapTlsEnabled(),
    ]);

    $ui->groupStart('ldap-connection', __('Directory connection'));

    $ui->select([
        'id' => 'ldap_server_type',
        'name' => 'ldap_server_type',
        'label' => $ui->label(__('Server type'), 'Server Type'),
        'placeholder' => $ui->label(__('Server type'), 'Server Type'),
        'items' => $_getvar('serverTypes'),
        'class' => 'sel-chosen-usergroup',
        'width' => 'md',
    ]);

    $ui->field([
        'id' => 'ldap_server',
        'name' => 'ldap_server',
        'type' => 'text',
        'width' => 'lg',
        'mono' => true,
        'label' => __('Server'),
        'value' => $configData->getLdapServer() ?? '',
        'help' => [
            __('Hostname or IP address of LDAP server.'),
            __('Examples:'),
            ['items' => ['ldap.example.org', 'ldap://ldap.example.org', 'ldaps://ldap.example.org']],
        ],
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $ui->field([
        'id' => 'ldap_binduser',
        'name' => 'ldap_binduser',
        'type' => 'text',
        'width' => 'xl',
        'mono' => true,
        'label' => $ui->label(__('Bind user'), 'Bind User'),
        'value' => $configData->getLdapBindUser() ?? '',
        'help' => [
            __('User to connect to LDAP service.'),
            __('Examples:'),
            ['items' => ['cn=syspass,ou=Users,dc=syspass,o=org', 'syspass']],
        ],
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $hasBindPass = (bool)$configData->getLdapBindPass();
    $ui->field([
        'id' => 'ldap_bindpass',
        'name' => 'ldap_bindpass',
        'password' => 'full',
        'width' => 'md',
        'label' => $ui->label(__('Bind password'), 'Bind Password'),
        'value' => $hasBindPass ? '***' : '',
        'hint' => $hasBindPass
            ? __('This isn\'t the real LDAP password. You should set the real one before checking or importing LDAP objects')
            : null,
        'help' => __('LDAP connection user\'s password'),
        'attrs' => [
            'maxlength' => 128,
            'autocomplete' => 'new-password',
        ],
    ]);

    $ui->field([
        'id' => 'ldap_base',
        'name' => 'ldap_base',
        'type' => 'text',
        'width' => 'full',
        'mono' => true,
        'label' => __('Search base'),
        'value' => $configData->getLdapBase() ?? '',
        'help' => [
            __('LDAP base to perform the LDAP users search.'),
            __('Examples:'),
            ['items' => ['cn=Users,dc=example,dc=org', 'ou=AdminUsers,dc=example,o=org']],
        ],
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $ui->field([
        'id' => 'ldap_group',
        'name' => 'ldap_group',
        'type' => 'text',
        'width' => 'full',
        'mono' => true,
        'label' => __('Group'),
        'value' => $configData->getLdapGroup() ?? '',
        'help' => [
            __('LDAP group which user must belong to for granting to log in.'),
            __('This group needs to be placed in the LDAP search base.'),
            __('Examples:'),
            ['items' => ['cn=GRP_SPUSERS,cn=Users,dc=example,dc=org', 'GRP_SPUSERS']],
        ],
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $ui->select([
        'id' => 'ldap_defaultgroup',
        'name' => 'ldap_defaultgroup',
        'label' => $ui->label(__('Default group'), 'Default Group'),
        'placeholder' => __('Select Group'),
        'items' => $_getvar('userGroups'),
        'selected' => [$configData->getLdapDefaultGroup()],
        'class' => 'sel-chosen-usergroup',
        'width' => 'md',
        'help' => __('Sets the default users group for newly created LDAP users'),
    ]);

    $ui->select([
        'id' => 'ldap_defaultprofile',
        'name' => 'ldap_defaultprofile',
        'label' => $ui->label(__('Default profile'), 'Default Profile'),
        'placeholder' => __('Select Profile'),
        'items' => $_getvar('userProfiles'),
        'selected' => [$configData->getLdapDefaultProfile()],
        'class' => 'sel-chosen-profile',
        'width' => 'md',
        'help' => __('Sets the default profile for the newly created LDAP users.'),
    ]);

    $ui->groupEnd();

    $ui->groupStart('ldap-advanced', $ui->label(__('Advanced settings'), 'Advanced Settings'));

    $ui->field([
        'id' => 'ldap_filter_user_object',
        'name' => 'ldap_filter_user_object',
        'type' => 'text',
        'width' => 'full',
        'mono' => true,
        'label' => $ui->label(__('User filter'), 'User Filter'),
        'value' => $configData->getLdapFilterUserObject() ?? '',
        'help' => [
            __('LDAP filter for user objects lookup.'),
            __('Examples:'),
            ['items' => [
                '(|(objectClass=inetOrgPerson)(objectClass=person)(objectClass=simpleSecurityObject))',
                '(objectClass=inetOrgPerson)',
            ]],
        ],
    ]);

    $ui->field([
        'id' => 'ldap_filter_group_object',
        'name' => 'ldap_filter_group_object',
        'type' => 'text',
        'width' => 'full',
        'mono' => true,
        'label' => $ui->label(__('Group filter'), 'Group Filter'),
        'value' => $configData->getLdapFilterGroupObject() ?? '',
        'help' => [
            __('LDAP filter for group objects lookup.'),
            __('Examples:'),
            ['items' => [
                '(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=group))',
                '(objectClass=groupOfNames)',
            ]],
        ],
    ]);

    $ui->select([
        'id' => 'ldap_filter_user_attributes',
        'name' => 'ldap_filter_user_attributes[]',
        'label' => $ui->label(__('User attributes'), 'User Attributes'),
        'items' => $_getvar('userAttributes'),
        'useNameAsValue' => true,
        'multiple' => true,
        'width' => 'xl',
        'data' => ['create' => 'true'],
        'help' => __('LDAP attributes to lookup the user login. Each attribute will be chained in an OR filter.'),
    ]);

    $ui->select([
        'id' => 'ldap_filter_group_attributes',
        'name' => 'ldap_filter_group_attributes[]',
        'label' => $ui->label(__('Group attributes'), 'Group Attributes'),
        'items' => $_getvar('groupAttributes'),
        'useNameAsValue' => true,
        'multiple' => true,
        'width' => 'xl',
        'data' => ['create' => 'true'],
        'help' => __('LDAP attributes to lookup the group name. Each attribute will be chained in an OR filter.'),
    ]);

    $ui->groupEnd();
    $ui->dependentsEnd();

    $ui->actions(
        [
            $ui->button([
                'type' => 'submit',
                'form' => 'frmLdap',
                'variant' => 'primary',
                'icon' => 'save',
                'label' => __('Save settings'),
            ]),
            $ui->button([
                'type' => 'button',
                'variant' => 'secondary',
                'class' => 'btn-action',
                'icon' => 'check_circle',
                'label' => __('Test connection'),
                'attrs' => [
                    'data-onclick' => 'ldap/check',
                    'data-action-route' => 'configLdap/check',
                    'data-src' => '#frmLdap',
                ],
            ]),
        ],
        [
            'label' => __('LDAP configuration actions'),
            'note' => __('Test connection checks the last saved LDAP configuration.'),
        ]
    );

    $ui->sectionEnd();

    $ui->sectionStart(
        'ldap-import',
        __('Import'),
        __('Preview matching directory objects or import users and groups using the connection settings above.'),
        'import_export'
    );

    $ui->select([
        'id' => 'ldap_login_attribute',
        'name' => 'ldap_login_attribute',
        'label' => $ui->label(__('Login attribute'), 'Login Attribute'),
        'required' => true,
        'width' => 'md',
        'options' => [
            'samaccountname' => 'sAMAccountName',
            'userprincipalname' => 'userPrincipalName',
            'uid' => 'uid',
            'login' => 'login',
        ],
        'selected' => ['samaccountname'],
        'help' => __('Defines the attribute for the user\'s login when importing.'),
    ]);

    $ui->select([
        'id' => 'ldap_username_attribute',
        'name' => 'ldap_username_attribute',
        'label' => $ui->label(__('Name attribute'), 'Name Attribute'),
        'required' => true,
        'width' => 'md',
        'options' => [
            'displayname' => 'displayName',
            'fullname' => 'fullName',
            'cn' => 'cn',
            'name' => 'name',
        ],
        'selected' => ['displayname'],
        'help' => __('Defines the attribute for the user\'s name when importing.'),
    ]);

    $ui->toggle([
        'id' => 'ldap_import_groups',
        'label' => $ui->label(__('Import groups'), 'Import Groups'),
        'checked' => false,
    ]);

    $ui->dependentsStart('ldap_import_groups', $ui->label(__('Import groups'), 'Import Groups'));
    $ui->select([
        'id' => 'ldap_groupname_attribute',
        'name' => 'ldap_groupname_attribute',
        'label' => $ui->label(__('Group name attribute'), 'Group Name Attribute'),
        'required' => true,
        'width' => 'md',
        'options' => [
            'cn' => 'cn',
            'name' => 'name',
        ],
        'help' => __('Defines the attribute for the user group name when importing.'),
    ]);
    $ui->dependentsEnd();

    $ui->field([
        'id' => 'ldap_import_filter',
        'name' => 'ldap_import_filter',
        'type' => 'text',
        'width' => 'full',
        'mono' => true,
        'label' => __('Filter'),
        'help' => __('Filter for importing LDAP users or groups.'),
    ]);

    $ui->actions(
        [
            $ui->button([
                'type' => 'button',
                'variant' => 'primary',
                'class' => 'btn-action',
                'icon' => 'get_app',
                'label' => __('Import directory users'),
                'attrs' => [
                    'data-onclick' => 'ldap/import',
                    'data-action-route' => 'configLdap/import',
                    'data-src' => '#frmLdap',
                ],
            ]),
            $ui->button([
                'type' => 'button',
                'variant' => 'secondary',
                'class' => 'btn-action',
                'icon' => 'search',
                'label' => __('Preview objects'),
                'attrs' => [
                    'data-onclick' => 'ldap/check',
                    'data-action-route' => 'configLdap/checkImport',
                    'data-src' => '#frmLdap',
                ],
            ]),
        ],
        [
            'label' => __('Directory import actions'),
        ]
    );

    $ui->sectionEnd();
    ?>
</form>

<?php
require __DIR__ . '/back-action.inc';
$ui->rootEnd();
