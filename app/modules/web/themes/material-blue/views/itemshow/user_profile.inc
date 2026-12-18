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

/**
 * @var ProfileData $profileData
 * @var UserProfile $profile
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserProfile;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$profile = $_getvar('profile');
$profileData = $_getvar('profileData');
$isView = (bool)$_getvar('isView');
$renderPermissionState = static function (string $name, bool $enabled) use ($isView): void {
    if ($isView): ?>
        <span class="sp-readonly-value"><?php echo $enabled ? __('Yes') : __('No'); ?></span>
    <?php else:
        $name = htmlspecialchars($name, ENT_QUOTES); ?>
        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect" for="<?php echo $name; ?>">
            <input type="checkbox" class="mdl-switch__input" id="<?php echo $name; ?>"
                   name="<?php echo $name; ?>"<?php echo $enabled ? ' checked' : ''; ?>/>
        </label>
    <?php endif;
};
?>

<div id="box-popup" class="sp-profile-dialog" aria-labelledby="profile-dialog-title">
    <h2 class="center">
        <span id="profile-dialog-title"><?php echo $_getvar('header'); ?></span>
        <button type="button" class="btn-popup-close mdl-button mdl-js-button mdl-button--icon"
                aria-label="<?php echo htmlspecialchars(__('Close'), ENT_QUOTES); ?>">
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </h2>

    <form method="post" name="frmProfile" id="frmProfile" class="form-action"
          data-onsubmit="appMgmt/save"
          data-action-route="<?php
          echo $_getvar('route', ''); ?>"
          data-hash="">

        <div class="mdl-tabs mdl-js-tabs mdl-js-ripple-effect">
            <div class="mdl-tabs__tab-bar">
                <a href="#account-panel"
                   class="mdl-tabs__tab is-active"><?php
                    echo __('Accounts'); ?></a>
                <a href="#management-panel"
                   class="mdl-tabs__tab"><?php
                    echo __('Management'); ?></a>
                <a href="#config-panel"
                   class="mdl-tabs__tab"><?php
                    echo __('Configuration'); ?></a>
                <a href="#other-panel"
                   class="mdl-tabs__tab"><?php
                    echo __('Others'); ?></a>
            </div>

            <div class="mdl-tabs__panel is-active" id="account-panel">
                <ul class="profile-list-action mdl-list">
                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Add'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Create new account'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accadd', $profileData->isAccAdd()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('View'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('View account details'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accview', $profileData->isAccView()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('View password'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('View account password'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accviewpass', $profileData->isAccViewPass()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('View History'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('View account history'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accviewhistory', $profileData->isAccViewHistory()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Edit'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Edit account'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accedit', $profileData->isAccEdit()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Edit Password'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Edit account password'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_acceditpass', $profileData->isAccEditPass()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Delete'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Remove account'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accdel', $profileData->isAccDelete()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Files'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('View account files'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accfiles', $profileData->isAccFiles()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Share Link'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Share link to account'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accpublinks', $profileData->isAccPublicLinks()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Private'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Create private account'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accprivate', $profileData->isAccPrivate()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Private for Group'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Create private account for group'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accprivategroup', $profileData->isAccPrivateGroup()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Permissions'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Assign permissions'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accpermissions', $profileData->isAccPermission()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Global search'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Global search'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accglobalsearch', $profileData->isAccGlobalSearch()); ?>
                        </span>
                    </li>
                </ul>
            </div>

            <div class="mdl-tabs__panel" id="management-panel">
                <ul class="profile-list-action mdl-list">
                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Users'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Users management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_users', $profileData->isMgmUsers()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Groups'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Groups management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_groups', $profileData->isMgmGroups()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Profiles'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Profiles management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_profiles', $profileData->isMgmProfiles()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Categories'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Categories management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_categories', $profileData->isMgmCategories()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Tags'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Tags management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_tags', $profileData->isMgmTags()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Clients'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Customers management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_customers', $profileData->isMgmCustomers()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Custom Fields'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Custom fields management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_customfields', $profileData->isMgmCustomFields()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('API Authorizations'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('API authorizations management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_apitokens', $profileData->isMgmApiTokens()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Public Links'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Links management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_publinks', $profileData->isMgmPublicLinks()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Accounts'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Accounts management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_accounts', $profileData->isMgmAccounts()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Files'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Files management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_files', $profileData->isMgmFiles()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Default Values'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Default Values Management'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_items_preset', $profileData->isMgmItemsPreset()); ?>
                        </span>
                    </li>
                </ul>
            </div>

            <div class="mdl-tabs__panel" id="config-panel">
                <ul class="profile-list-action mdl-list">
                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('General'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('General Configuration'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_config', $profileData->isConfigGeneral()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Encryption'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Encryption options'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_configmpw', $profileData->isConfigEncryption()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Backup'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Make a backup and export'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_configback', $profileData->isConfigBackup()); ?>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Import'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('Make accounts import'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_configimport', $profileData->isConfigImport()); ?>
                        </span>
                    </li>
                </ul>
            </div>

            <div class="mdl-tabs__panel" id="other-panel">
                <ul class="profile-list-action mdl-list">
                    <li class="mdl-list__item mdl-list__item--two-line">
                        <span class="mdl-list__item-primary-content">
                            <i class="material-icons  mdl-list__item-icon">vpn_key</i>
                            <span><?php
                                echo __('Event Log'); ?></span>
                            <span class="mdl-list__item-sub-title"><?php
                                echo __('View event log'); ?></span>
                        </span>

                        <span class="mdl-list__item-secondary-action">
                            <?php $renderPermissionState('profile_eventlog', $profileData->isEvl()); ?>
                        </span>
                    </li>
                </ul>
            </div>
        </div>

        <table class="popup-data">
            <tbody>
            <tr>
                <td class="descField"><?php
                    echo __('Name'); ?></td>
                <td class="valField">
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="profile_name" name="profile_name" type="text"
                               required
                               class="mdl-textfield__input"
                               value="<?php
                               echo htmlspecialchars($profile->getName(), ENT_QUOTES); ?>"
                               maxlength="50" <?php
                        echo $_getvar('readonly'); ?>>
                        <label class="mdl-textfield__label"
                               for="profile_name"><?php
                            echo __('Profile name'); ?></label>
                    </div>
                </td>
            </tr>

            <?php
            if ($_getvar('isView')): ?>
                <tr>
                    <td class="descField"><?php
                        echo __('Used by'); ?></td>
                    <td class="valField">
                        <div class="lowres-title"><?php
                            echo __('Used by'); ?></div>
                        <div class="list-wrap">
                            <ul class="mdl-list">
                                <?php
                                foreach ($_getvar('usedBy') as $user): ?>
                                    <li class="mdl-list__item mdl-list__item">
                                        <span class="mdl-list__item-primary-content">
                                        <i class="material-icons mdl-list__item-icon">person</i>
                                            <?php
                                            echo $user->login; ?>
                                        </span>
                                    </li>
                                <?php
                                endforeach; ?>
                            </ul>
                        </div>
                    </td>
                </tr>

            <?php
            endif; ?>

            </tbody>
        </table>

        <input type="hidden" name="isAjax" value="1">
    </form>

    <?php
    if (!$_getvar('isView')): ?>
        <div class="action-in-box">
            <button form="frmProfile"
                    class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                    echo $icons->save()->getClassButton(); ?>"
                    title="<?php
                    echo $icons->save()->getTitle(); ?>">
                <i class="material-icons"><?php
                    echo $icons->save()->getIcon(); ?></i>
            </button>
        </div>
    <?php
    endif; ?>
</div>
