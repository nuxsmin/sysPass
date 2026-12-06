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

$isAdminApp = (bool)$_getvar('isAdminApp');
$totpPolicyHttps = (bool)$_getvar('totpPolicyHttps');
$totpMandatory = (bool)$_getvar('totpMandatory');
$totpActorEnrolled = (bool)$_getvar('totpActorHasActiveEnrollment');
$canManageTotpPolicy = $isAdminApp && $totpPolicyHttps && $totpActorEnrolled;
$totpPolicySubtitle = !$isAdminApp
    ? __('Only application administrators can change the mandatory authenticator policy.')
    : (!$totpPolicyHttps
        ? __('HTTPS is required to change the mandatory authenticator policy.')
        : (!$totpActorEnrolled
            ? ($totpMandatory
                ? __('Activate or set up your own authenticator in User preferences → Security before changing this policy.')
                : __('Set up your own authenticator in User preferences → Security before enabling this policy. Enabling signs out all active web sessions.'))
            : __('Require every web user to confirm a TOTP authenticator. Enabling signs out all active web sessions.')));

$ui->sectionStart('general-auth', __('Authentication'), null, 'verified_user');

$ui->groupStart('general-auth-totp', __('Two-factor authentication'));
$ui->toggle([
    'id' => 'totp_mandatory_enabled',
    'name' => 'totp_mandatory_enabled',
    'label' => __('Require two-factor authentication for all users'),
    'labelId' => 'totp_mandatory_label',
    'descId' => 'totp_mandatory_guidance',
    'description' => $totpPolicySubtitle,
    'checked' => $totpMandatory,
    'disabled' => !$canManageTotpPolicy,
    'prefix' => $canManageTotpPolicy ? '<input type="hidden" name="totp_policy_present" value="1"/>' : '',
]);
$ui->groupEnd();

$ui->groupStart('general-auth-basic', __('HTTP Auth Basic and SSO'));
$ui->toggle([
    'id' => 'authbasic_enabled',
    'label' => __('Use Auth Basic'),
    'description' => __('Use Auth Basic for authorizing accesses to the application'),
    'checked' => $configData->isAuthBasicEnabled(),
]);

$ui->dependentsStart('authbasic_enabled', __('Use Auth Basic'));
$ui->toggle([
    'id' => 'authbasicautologin_enabled',
    'label' => __('Use Auth Basic SSO'),
    'description' => __('Use auto-login through Auth Basic'),
    'checked' => $configData->isAuthBasicAutoLoginEnabled(),
]);

$ui->field([
    'id' => 'authbasic_domain',
    'name' => 'authbasic_domain',
    'type' => 'text',
    'width' => 'md',
    'mono' => true,
    'label' => __('Domain'),
    'value' => $configData->getAuthBasicDomain() ?? '',
    'help' => __('The domain will be added to sysPass user name for checking against the Auth Basic one.'),
    'attrs' => [
        'maxlength' => 128,
    ],
]);

$ui->select([
    'id' => 'sso_defaultgroup',
    'name' => 'sso_defaultgroup',
    'label' => $ui->label(__('Default group'), 'Default Group'),
    'placeholder' => __('Select Group'),
    'items' => $_getvar('userGroups'),
    'selected' => [$configData->getSsoDefaultGroup()],
    'class' => 'sel-chosen-usergroup',
    'width' => 'md',
    'help' => __('Sets the default users group for newly created SSO users'),
]);

$ui->select([
    'id' => 'sso_defaultprofile',
    'name' => 'sso_defaultprofile',
    'label' => $ui->label(__('Default profile'), 'Default Profile'),
    'placeholder' => __('Select Profile'),
    'items' => $_getvar('userProfiles'),
    'selected' => [$configData->getSsoDefaultProfile()],
    'class' => 'sel-chosen-profile',
    'width' => 'md',
    'help' => __('Sets the default profile for the newly created SSO users.'),
]);
$ui->dependentsEnd();
$ui->groupEnd();

$ui->groupStart('general-auth-tokens', __('API tokens'));
$ui->field([
    'id' => 'auth_token_default_time',
    'name' => 'auth_token_default_time',
    'type' => 'number',
    'width' => 'xs',
    'unit' => __('days'),
    'label' => __('Default token lifetime'),
    'value' => (int)ceil($configData->getAuthTokenDefaultTime() / 86400),
    'help' => __('Default lifetime in days for newly created API authorizations.'),
    'attrs' => [
        'min' => 1,
    ],
]);

$ui->field([
    'id' => 'auth_token_max_time',
    'name' => 'auth_token_max_time',
    'type' => 'number',
    'width' => 'xs',
    'unit' => __('days'),
    'label' => __('Maximum token lifetime'),
    'value' => (int)ceil($configData->getAuthTokenMaxTime() / 86400),
    'disabled' => !$isAdminApp,
    'help' => __('Maximum lifetime in days allowed for newly created or updated API authorizations.'),
    'attrs' => [
        'min' => 1,
    ],
]);
$ui->groupEnd();

$ui->sectionEnd();
