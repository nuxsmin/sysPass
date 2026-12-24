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
 * @var ItemPreset $preset
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use SP\Modules\Web\Html\ContextualHelp;

use function SP\__;

$preset = $_getvar('preset');
$isPasswordPreset = $preset->getType() === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD;
$isPermissionPreset = $preset->getType() === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION;
$isPrivatePreset = $preset->getType() === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE;
$isTimeoutPreset = $preset->getType() === ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
$usesPresetDialog = $isPasswordPreset || $isPermissionPreset || $isPrivatePreset || $isTimeoutPreset;
$isReadOnlyPreset = ($isPrivatePreset || $isTimeoutPreset) && $_getvar('isView');
$hasStandardPriority = $isPasswordPreset || $isPermissionPreset || $isPrivatePreset;
if ($isPasswordPreset) {
    $dialogClass = 'sp-password-preset';
    $dialogTitle = $_getvar('header');
} elseif ($isPrivatePreset) {
    $dialogClass = 'sp-private-preset';
    $dialogTitle = $_getvar('isView') ? __('View Private Account Preset')
        : ($preset->getId() ? __('Edit Private Account Preset') : __('New Private Account Preset'));
} elseif ($isPermissionPreset) {
    $dialogClass = 'sp-permission-preset';
    $dialogTitle = $_getvar('isView') ? __('View Permission Preset')
        : ($preset->getId() ? __('Edit Permission Preset') : __('New Permission Preset'));
} elseif ($isTimeoutPreset) {
    $dialogClass = 'sp-timeout-preset';
    $dialogTitle = sprintf('%s — %s', $_getvar('header'), $_getvar('presetName'));
}
?>

<div id="box-popup"<?php if ($usesPresetDialog): ?>
     class="sp-item-preset-dialog <?= $dialogClass ?>"
     aria-labelledby="item-preset-title"<?php endif; ?>>
    <?php if ($usesPresetDialog): ?>
    <h2 class="center">
        <span id="item-preset-title"><?= htmlspecialchars($dialogTitle, ENT_QUOTES) ?></span>
        <button type="button" class="btn-popup-close mdl-button mdl-js-button mdl-button--icon"
                aria-label="<?= htmlspecialchars(__('Close'), ENT_QUOTES) ?>">
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </h2>
    <?php else: ?>
    <h2 class="center"><?php
        echo $_getvar('header'); ?><i
                class="btn-popup-close material-icons">close</i></h2>
    <?php endif; ?>

    <div class="mdl-tabs<?= $usesPresetDialog ? '' : ' mdl-js-tabs mdl-js-ripple-effect' ?>">
        <form method="post" name="frmItemPreset" id="frmItemPreset"
              class="form-action"
              <?php if ($usesPresetDialog): ?>data-tab-set<?php endif; ?>
              <?php if ($isPasswordPreset): ?>data-unconfirmed-message="<?= htmlspecialchars(
                  __('The save could not be confirmed. Check the preset in Preset Values before trying again.'),
                  ENT_QUOTES
              ) ?>"<?php endif; ?>
              <?php if (!$isReadOnlyPreset): ?>data-onsubmit="appMgmt/save"
              data-action-route="<?php
              echo $_getvar('route', ''); ?>"
              data-hash=""<?php endif; ?>>

            <div class="mdl-tabs__tab-bar"<?php if ($usesPresetDialog): ?>
                 data-tab-list role="tablist" aria-labelledby="item-preset-title"<?php endif; ?>>
                <a href="#general-panel" class="mdl-tabs__tab is-active"<?php if ($usesPresetDialog): ?>
                   id="item-preset-general-tab" role="tab" aria-controls="general-panel" aria-selected="true" tabindex="0"<?php endif; ?>>
                    <?= __('General') ?></a>
                <a href="#presets-panel" class="mdl-tabs__tab"<?php if ($usesPresetDialog): ?>
                   id="item-preset-values-tab" role="tab" aria-controls="presets-panel" aria-selected="false" tabindex="-1"<?php endif; ?>>
                    <?= $_getvar('presetName') ?></a>
            </div>

            <div class="mdl-tabs__panel is-active" id="general-panel"<?php if ($usesPresetDialog): ?>
                 role="tabpanel" aria-labelledby="item-preset-general-tab"<?php endif; ?>
                 <?= $isReadOnlyPreset ? 'tabindex="0"' : '' ?>>
                <table class="popup-data">
                    <tbody>
                    <tr>
                        <td class="descField"><?php
                            echo __('User'); ?></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('User'); ?></div>

                            <select id="selUser" name="user_id"
                                    class="select-box select-box-deselect"
                                    title="<?php
                                    echo __('User'); ?>" <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select User'); ?></option>
                                <?php
                                /** @var SelectItem $user */
                                foreach ($_getvar('users') as $user): ?>
                                    <option
                                            value="<?php
                                            echo $user->getId(); ?>" <?php
                                    echo $user->isSelected() ? 'selected' : ''; ?>><?php
                                        echo htmlspecialchars($user->getName(), ENT_QUOTES); ?></option>
                                <?php
                                endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <tr>
                        <td class="descField"><?php
                            echo __('Group'); ?></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('Group'); ?></div>

                            <select id="selUserGroup" name="user_group_id"
                                    class="select-box select-box-deselect"
                                    title="<?php
                                    echo __('Group'); ?>" <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Group'); ?></option>
                                <?php
                                /** @var SelectItem $userGroup */
                                foreach ($_getvar('userGroups') as $userGroup): ?>
                                    <option
                                            value="<?php
                                            echo $userGroup->getId(); ?>" <?php
                                    echo $userGroup->isSelected() ? 'selected' : ''; ?>><?php
                                        echo htmlspecialchars($userGroup->getName(), ENT_QUOTES); ?></option>
                                <?php
                                endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <tr>
                        <td class="descField"><?php
                            echo __('Profile'); ?></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('Profile'); ?></div>

                            <select id="selUserProfile" name="user_profile_id"
                                    class="select-box select-box-deselect"
                                    title="<?php
                                    echo __('Profile'); ?>" <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Profile'); ?></option>
                                <?php
                                /** @var SelectItem $userProfile */
                                foreach ($_getvar('userProfiles') as $userProfile): ?>
                                    <option
                                            value="<?php
                                            echo $userProfile->getId(); ?>" <?php
                                    echo $userProfile->isSelected() ? 'selected' : ''; ?>><?php
                                        echo htmlspecialchars($userProfile->getName(), ENT_QUOTES); ?></option>
                                <?php
                                endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <tr>
                        <td class="descField">
                            <?php
                            echo __('Priority'); ?>

                            <?= ContextualHelp::render(
                                'preset-priority-help',
                                __('Priority'),
                                ($hasStandardPriority || $isTimeoutPreset) ? [
                                    __('A preset is eligible when any selected scope matches your user, primary group, an additional group you belong to, or your profile.'),
                                    __('sysPass selects the eligible preset with the highest score. The score is the entered priority plus one bonus based on the first filled scope in this order: User (+3), Group (+2), Profile (+1).'),
                                    __('Avoid equal scores for matching presets. If scores tie, the selected preset can vary.'),
                                    ...($isPrivatePreset ? [__('A private account preset with no scope matches nobody.')] : []),
                                    ...($isTimeoutPreset ? [
                                        __('sysPass checks the client address against the selected preset. If the address does not match, sysPass uses the current session timeout or the site setting.'),
                                    ] : []),
                                ] : __('Assignment priority if values match with others assigned by user, group or profile.')
                            ) ?>
                        </td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="priority" name="priority" aria-describedby="preset-priority-help"
                                       type="number" step="1"
                                       pattern="[0-9]{1,3}"
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       maxlength="3" min="<?= ItemPreset::PRIORITY_MIN ?>"
                                       max="<?= $hasStandardPriority ? ItemPreset::PRIORITY_MAX : 128 ?>"
                                       value="<?= $preset->getPriority() ?>" <?= $isReadOnlyPreset ? 'disabled' : '' ?>/>
                                <label class="mdl-textfield__label"
                                       for="priority"><?php
                                    echo __('Assignment Priority'); ?></label>
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td class="descField"></td>
                        <td class="valField">
                            <ul class="mdl-list">
                                <li class="mdl-list__item mdl-list__item--two-line">
                                    <div class="mdl-switch__box">
                                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                               for="fixed_enabled">
                                            <input type="checkbox"
                                                   id="fixed_enabled"
                                                   class="mdl-switch__input"
                                                   <?php if ($isPermissionPreset): ?>aria-describedby="permission-preset-forced-description"<?php endif; ?>
                                                   <?php if ($isPrivatePreset): ?>
                                                   aria-labelledby="private-preset-forced-label"
                                                   aria-describedby="private-preset-forced-description"
                                                   <?php endif; ?>
                                                   <?php if ($isTimeoutPreset): ?>
                                                   aria-labelledby="timeout-preset-forced-label"
                                                   aria-describedby="timeout-preset-forced-description"
                                                   <?php endif; ?>
                                                   name="fixed_enabled" <?php
                                            echo $preset->getFixed() ? 'checked' : ''; ?> <?= $isReadOnlyPreset ? 'disabled' : '' ?>/>
                                        </label>
                                    </div>

                                    <span class="mdl-list__item-primary-content">
                                <span<?php if ($isPrivatePreset): ?> id="private-preset-forced-label"<?php elseif ($isTimeoutPreset): ?>
                                      id="timeout-preset-forced-label"<?php endif; ?>>
                                    <?= __('Forced') ?></span>
                                <span class="mdl-list__item-sub-title"<?php if ($isPermissionPreset): ?>
                                      id="permission-preset-forced-description"<?php elseif ($isPrivatePreset): ?>
                                      id="private-preset-forced-description"<?php elseif ($isTimeoutPreset): ?>
                                      id="timeout-preset-forced-description"<?php endif; ?>>
                                    <?php if ($isPasswordPreset): ?>
                                        <?= __('With Forced on, a password you supply must meet the selected preset’s rules.') ?>
                                        <?= __('With Forced off, the normal password checks apply.') ?>
                                        <?= __('Only the selected preset can supply preset rules.') ?>
                                    <?php elseif ($isPermissionPreset): ?>
                                        <?= __('The selected preset fills in grants on the New Account form.') ?>
                                        <?= __('With Forced on, sysPass applies those grants when you save a new or changed account. A preset grant can change the View or Edit permission for a user or group already listed.') ?>
                                    <?php elseif ($isPrivatePreset): ?>
                                        <?= __('With Forced off, the selected preset supplies defaults for new and copied accounts. You can change them if you have permission.') ?>
                                        <?= __('With Forced on, sysPass replaces both privacy settings when you save an account.') ?>
                                        <?= __('An enabled user setting applies only when you own the account. An enabled group setting applies only when your primary group matches the account’s group.') ?>
                                    <?php elseif ($isTimeoutPreset): ?>
                                        <?= __('The selected timeout applies with Forced on or off.') ?>
                                    <?php else: ?>
                                        <?= __('Enforces the values to be set either on creating or updating an item.') ?>
                                        <br>
                                        <?= __('Values will be merged with the existing ones.') ?>
                                    <?php endif; ?>
                                </span>
                            </span>
                                </li>
                            </ul>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>

            <div class="mdl-tabs__panel" id="presets-panel"<?php if ($usesPresetDialog): ?>
                 role="tabpanel" aria-labelledby="item-preset-values-tab" hidden<?php endif; ?>
                 <?= $isReadOnlyPreset ? 'tabindex="0"' : '' ?>>
                <?php
                if ($_getvar('typeTemplate')) : include $this->includeTemplate(
                    $_getvar('typeTemplate'),
                    'itemshow'
                ); endif; ?>
            </div>


            <input type="hidden" name="type"
                   value="<?php
                   echo $preset->getType(); ?>">
            <input type="hidden" name="isAjax" value="1">
        </form>
    </div>
    <?php if ($usesPresetDialog && !$_getvar('isView')): ?>
    <div class="action-in-box sp-dialog-footer">
        <button type="button" class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
            <?= __('Cancel') ?>
        </button>
        <button type="submit" form="frmItemPreset" class="mdl-button mdl-js-button sp-btn-primary">
            <?= __('Save') ?>
        </button>
    </div>
    <?php elseif (!$isReadOnlyPreset): ?>
    <div class="action-in-box">
        <button
                class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                echo $icons->save()->getClassButton(); ?>"
                form="frmItemPreset"
                <?php if ($isTimeoutPreset): ?>aria-label="<?= htmlspecialchars($icons->save()->getTitle(), ENT_QUOTES) ?>"<?php endif; ?>
                title="<?php
                echo $icons->save()->getTitle(); ?>">
            <i class="material-icons"<?= $isTimeoutPreset ? ' aria-hidden="true"' : '' ?>><?php
                echo $icons->save()->getIcon(); ?></i>
        </button>
    </div>
    <?php endif; ?>
</div>
