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
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */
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
?>

<div id="title" class="titleNormal">
    <i class="material-icons">verified_user</i>
    <?php
    echo __('Authentication'); ?>
</div>

<table id="tblAuth" class="data tblConfig">
    <tr>
        <td class="descField"></td>
        <td class="valField">
            <ul class="config-auth-list-action mdl-list">
                <li class="mdl-list__item mdl-list__item--two-line">
                    <div class="mdl-switch__box">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="authbasic_enabled">
                            <input type="checkbox" id="authbasic_enabled"
                                   class="mdl-switch__input"
                                   name="authbasic_enabled" <?php
                            echo $configData->isAuthBasicEnabled() ? 'checked' : ''; ?>/>
                        </label>
                    </div>

                    <span class="mdl-list__item-primary-content">
                        <span><?php
                            echo __('Use Auth Basic'); ?></span>
                        <span class="mdl-list__item-sub-title"><?php
                            echo __('Use Auth Basic for authorizing accesses to the application'); ?></span>
                    </span>
                </li>

                <li class="mdl-list__item mdl-list__item--two-line">
                    <div class="mdl-switch__box">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="authbasicautologin_enabled">
                            <input type="checkbox"
                                   id="authbasicautologin_enabled"
                                   class="mdl-switch__input"
                                   name="authbasicautologin_enabled" <?php
                            echo $configData->isAuthBasicAutoLoginEnabled() ? 'checked' : ''; ?>/>
                        </label>
                    </div>

                    <span class="mdl-list__item-primary-content">
                        <span><?php
                            echo __('Use Auth Basic SSO'); ?></span>
                        <span class="mdl-list__item-sub-title"><?php
                            echo __('Use auto-login through Auth Basic'); ?></span>
                    </span>
                </li>

                <li class="mdl-list__item mdl-list__item--two-line">
                    <div class="mdl-switch__box">
                        <?php if ($canManageTotpPolicy): ?>
                            <input type="hidden" name="totp_policy_present" value="1"/>
                        <?php endif; ?>
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="totp_mandatory_enabled">
                            <input type="checkbox"
                                   id="totp_mandatory_enabled"
                                   class="mdl-switch__input"
                                   name="totp_mandatory_enabled"
                                   aria-labelledby="totp_mandatory_label"
                                   aria-describedby="totp_mandatory_guidance"
                                <?php echo $totpMandatory ? 'checked' : ''; ?>
                                <?php echo !$canManageTotpPolicy ? 'disabled' : ''; ?>/>
                        </label>
                    </div>

                    <span class="mdl-list__item-primary-content">
                        <span id="totp_mandatory_label"><?php
                            echo __('Require two-factor authentication for all users'); ?></span>
                        <span id="totp_mandatory_guidance" class="mdl-list__item-sub-title"><?php
                            echo htmlspecialchars($totpPolicySubtitle, ENT_QUOTES); ?></span>
                    </span>
                </li>
            </ul>
        </td>
    </tr>
    <tr>
        <td class="descField">
            <?php
            echo __('Domain'); ?>
            <div id="help-domain"
                 class="icon material-icons <?php
                 echo $icons->help()->getClass(); ?>"><?php
                echo $icons->help()->getIcon(); ?></div>
            <div class="mdl-tooltip mdl-tooltip--large" for="help-domain">
                <p>
                    <?php
                    echo __(
                        'The domain will be added to sysPass user name for checking against the Auth Basic one.'
                    ); ?>
                </p>
            </div>
        </td>
        <td class="valField">
            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                <input id="authbasic_domain" name="authbasic_domain" type="text"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       maxlength="128"
                       value="<?php
                       echo htmlspecialchars($configData->getAuthBasicDomain(), ENT_QUOTES); ?>">
                <label class="mdl-textfield__label"
                       for="authbasic_domain"><?php
                    echo __('Domain name'); ?></label>
            </div>
        </td>
    </tr>
    <tr>
        <td class="descField">
            <?php
            echo __('Default Group'); ?>
            <div id="help-sso_defaultgroup"
                 class="icon material-icons <?php
                 echo $icons->help()->getClass(); ?>"><?php
                echo $icons->help()->getIcon(); ?></div>
            <div class="mdl-tooltip mdl-tooltip--large"
                 for="help-sso_defaultgroup">
                <p>
                    <?php
                    echo __('Sets the default users group for newly created SSO users'); ?>
                </p>
            </div>
        </td>
        <td class="valField">
            <div class="lowres-title"><?php
                echo __('Default Group'); ?></div>

            <select id="sso_defaultgroup" name="sso_defaultgroup"
                    class="select-box sel-chosen-usergroup">
                <option value=""><?php
                    echo __('Select Group'); ?></option>
                <?php
                /** @var SelectItem $userGroup */
                foreach ($_getvar('userGroups') as $userGroup): ?>
                    <option
                            value="<?php
                            echo $userGroup->getId(); ?>" <?php
                    echo $userGroup->getId() === $configData->getSsoDefaultGroup() ? 'selected' : ''; ?>><?php
                        echo htmlspecialchars($userGroup->getName(), ENT_QUOTES); ?></option>
                <?php
                endforeach; ?>
            </select>
        </td>
    </tr>
    <tr>
        <td class="descField">
            <?php
            echo __('Default Profile'); ?>
            <div id="help-sso_defaultprofile"
                 class="icon material-icons <?php
                 echo $icons->help()->getClass(); ?>"><?php
                echo $icons->help()->getIcon(); ?></div>
            <div class="mdl-tooltip mdl-tooltip--large"
                 for="help-sso_defaultprofile">
                <p>
                    <?php
                    echo __('Sets the default profile for the newly created SSO users.'); ?>
                </p>
            </div>
        </td>
        <td class="valField">
            <div class="lowres-title"><?php
                echo __('Default Profile'); ?></div>

            <select id="sso_defaultprofile" name="sso_defaultprofile"
                    class="select-box sel-chosen-profile">
                <option value=""><?php
                    echo __('Select User'); ?></option>
                <?php
                /** @var SelectItem $userProfile */
                foreach ($_getvar('userProfiles') as $userProfile): ?>
                    <option
                            value="<?php
                            echo $userProfile->getId(); ?>" <?php
                    echo ($userProfile->getId() === $configData->getSsoDefaultProfile()) ? 'selected' : ''; ?>><?php
                        echo htmlspecialchars($userProfile->getName(), ENT_QUOTES); ?></option>
                <?php
                endforeach; ?>
            </select>
        </td>
    </tr>
    <tr>
        <td class="descField">
            <?php
            echo __('Default token lifetime (days)'); ?>
            <div id="help-auth_token_default_time"
                 class="icon material-icons <?php
                 echo $icons->help()->getClass(); ?>"><?php
                echo $icons->help()->getIcon(); ?></div>
            <div class="mdl-tooltip mdl-tooltip--large"
                 for="help-auth_token_default_time">
                <p>
                    <?php
                    echo __('Default lifetime in days for newly created API authorizations.'); ?>
                </p>
            </div>
        </td>
        <td class="valField">
            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                <input id="auth_token_default_time" name="auth_token_default_time"
                       type="number"
                       min="1"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       value="<?php
                       echo (int)ceil($configData->getAuthTokenDefaultTime() / 86400); ?>"/>
                <label class="mdl-textfield__label"
                       for="auth_token_default_time"><?php
                    echo __('Default token lifetime (days)'); ?></label>
            </div>
        </td>
    </tr>
    <tr>
        <td class="descField">
            <?php
            echo __('Maximum token lifetime (days)'); ?>
            <div id="help-auth_token_max_time"
                 class="icon material-icons <?php
                 echo $icons->help()->getClass(); ?>"><?php
                echo $icons->help()->getIcon(); ?></div>
            <div class="mdl-tooltip mdl-tooltip--large"
                 for="help-auth_token_max_time">
                <p>
                    <?php
                    echo __('Maximum lifetime in days allowed for newly created or updated API authorizations.'); ?>
                </p>
            </div>
        </td>
        <td class="valField">
            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                <input id="auth_token_max_time" name="auth_token_max_time"
                       type="number"
                       min="1"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       value="<?php
                       echo (int)ceil($configData->getAuthTokenMaxTime() / 86400); ?>"
                    <?php
                    echo !$_getvar('isAdminApp') ? 'disabled' : ''; ?>/>
                <label class="mdl-textfield__label"
                       for="auth_token_max_time"><?php
                    echo __('Maximum token lifetime (days)'); ?></label>
            </div>
        </td>
    </tr>
</table>
