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
 * @var User $user
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_render
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\User\Models\User;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$user = $_getvar('user');
$isView = (bool)$_getvar('isView');
$detailsOnly = (bool)$_getvar('detailsOnly');
$isCreate = (bool)$_getvar('createAction');
$email = (string)$user->getEmail();
?>

<div id="box-popup"
     class="sp-dialog sp-dialog--user <?php echo $isView ? 'sp-dialog--view' : ''; ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="box-popup-title">
    <h2 class="center" id="box-popup-title"><?php
        echo $_getvar('header'); ?></h2>

    <div class="mdl-tabs mdl-js-tabs mdl-js-ripple-effect">
        <div class="mdl-tabs__tab-bar">
            <a href="#user-panel"
               class="mdl-tabs__tab is-active"><?php
                echo __('User'); ?></a>
            <?php if (!$detailsOnly): ?>
            <a href="#options-panel"
               class="mdl-tabs__tab"><?php
                echo __('Options'); ?></a>
            <?php endif; ?>

            <?php
            if ($isView): ?>
                <a href="#details-panel"
                   class="mdl-tabs__tab"><?php
                    echo __('Details'); ?></a>
            <?php
            endif; ?>
        </div>

        <form method="post" name="frmUsers" id="frmUsers" class="form-action"
              data-onsubmit="appMgmt/save"
              data-action-route="<?php
              echo $_getvar('route', ''); ?>"
              data-hash="">

            <div class="mdl-tabs__panel is-active" id="user-panel">
                <table class="popup-data">
                    <tbody>
                    <tr>
                        <td class="descField"><label for="name"><?php
                            echo __('Name'); ?></label></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label<?= $isCreate ? ' sp-new-user-name' : '' ?>">
                                <input id="name" name="name" type="text"
                                       required
                                       <?php if ($isCreate): ?>data-name-error="user-name-error"<?php endif; ?>
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       value="<?php
                                       echo htmlspecialchars($user->getName(), ENT_QUOTES); ?>"
                                       maxlength="80" <?php
                                echo $_getvar('readonly'); ?>>
                                <label class="mdl-textfield__label"
                                       for="name"><?php
                                    echo __('Full username'); ?></label>
                            </div>
                            <?php if ($isCreate): ?>
                                <span id="user-name-error" class="sp-new-user-name-error" hidden><?= __('Required') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>

                    <?php if (!$detailsOnly): ?>
                    <tr>
                        <td class="descField"><label for="login"><?php
                            echo __('Login'); ?></label></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="login" name="login" type="text"
                                       required
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       value="<?php
                                       echo htmlspecialchars($user->getLogin(), ENT_QUOTES); ?>"
                                       maxlength="80" <?php
                                echo $user->isLdap() ? 'readonly' : $_getvar('readonly'); ?>>
                                <label class="mdl-textfield__label"
                                       for="login"><?php
                                    echo __('Session login'); ?></label>
                            </div>
                            <?php
                            if ($user->isLdap()): ?>
                                <i class="material-icons <?php
                                echo $icons->ldapUser()->getClass(); ?>"
                                   title="<?php
                                   echo $icons->ldapUser()->getTitle(); ?>"><?php
                                    echo $icons->ldapUser()->getIcon(); ?></i>
                            <?php
                            endif; ?>
                        </td>
                    </tr>

                    <?php
                    if ($_getvar('isUseSSO')): ?>
                        <tr>
                            <td class="descField"><label for="login_sso"><?php
                                echo __('SSO Login'); ?></label></td>
                            <td class="valField">
                                <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                    <input id="login_sso" name="login_sso"
                                           type="text"
                                           class="mdl-textfield__input mdl-color-text--indigo-400"
                                           value="<?php
                                           echo htmlspecialchars((string)$user->getSsoLogin(), ENT_QUOTES); ?>"
                                           maxlength="100" <?php
                                    echo $_getvar('readonly'); ?>>
                                    <label class="mdl-textfield__label"
                                           for="login_sso"><?php
                                        echo __('Session login with SSO'); ?></label>
                                </div>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <tr>
                        <td class="descField"><label for="email"><?php
                            echo __('Email'); ?></label></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="email" name="email" type="email"
                                       required
                                       <?php if ($isView && $email === ''): ?>placeholder="—"<?php endif; ?>
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       value="<?php
                                       echo htmlspecialchars($email, ENT_QUOTES); ?>"
                                       maxlength="50" <?php
                                echo $_getvar('readonly'); ?>>
                                <label class="mdl-textfield__label"
                                       for="email"><?php
                                    echo __('Email address'); ?></label>
                            </div>
                        </td>

                    </tr>

                    <?php
                    if ($isCreate): ?>
                        <tr>
                            <td class="descField"><label for="password"><?php
                                echo __('Password'); ?></label></td>
                            <td class="valField">
                                <div class="form-control">
                                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                        <input id="password" name="password"
                                               type="password" required
                                               autocomplete="new-password"
                                               class="mdl-textfield__input passwordfield__input mdl-color-text--indigo-400">
                                        <label class="mdl-textfield__label"
                                               for="password"><?php
                                            echo __('Password'); ?></label>
                                    </div>
                                </div>
                            </td>
                        </tr>

                        <tr>
                            <td class="descField"><label for="password_repeat"><?php
                                echo __('Password (repeat)'); ?></label></td>
                            <td class="valField">
                                <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                    <input id="password_repeat"
                                           name="password_repeat"
                                           type="password" required
                                           autocomplete="new-password"
                                           data-mismatch-msg="<?php echo htmlspecialchars(__('Passwords do not match'), ENT_QUOTES); ?>"
                                           class="mdl-textfield__input mdl-color-text--indigo-400">
                                    <label class="mdl-textfield__label"
                                           for="password_repeat"><?php
                                        echo __('Password (repeat)'); ?></label>
                                </div>
                                <div class="sp-field-error sp-password-match-error"
                                     role="alert"
                                     aria-live="polite"
                                     hidden></div>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <tr>
                        <td class="descField"><label for="userprofile_id"><?php
                            echo __('Profile'); ?></label></td>
                        <td class="valField">
                            <select id="userprofile_id" name="userprofile_id"
                                    class="select-box"
                                    required <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Profile'); ?></option>
                                <?php
                                /** @var SelectItem $profile */
                                foreach ($_getvar('profiles') as $profile): ?>
                                    <option
                                            value="<?php
                                            echo $profile->getId(); ?>" <?php
                                    echo ($profile->getId() === $user->getUserProfileId()) ? 'selected' : ''; ?>><?php
                                        echo htmlspecialchars($profile->getName(), ENT_QUOTES); ?></option>
                                <?php
                                endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <tr>
                        <td class="descField"><label for="usergroup_id"><?php
                            echo __('Group'); ?></label></td>
                        <td class="valField">
                            <select id="usergroup_id" name="usergroup_id"
                                    class="select-box"
                                    required <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Group'); ?></option>
                                <?php
                                /** @var SelectItem $group */
                                foreach ($_getvar('groups') as $group): ?>
                                    <option
                                            value="<?php
                                            echo $group->getId(); ?>" <?php
                                    echo ($group->getId() === $user->getUserGroupId()) ? 'selected' : ''; ?>><?php
                                        echo htmlspecialchars($group->getName(), ENT_QUOTES); ?></option>
                                <?php
                                endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <?php endif; ?>
                    <tr>
                        <td class="descField"><label for="notes"><?php
                            echo __('Notes'); ?></label></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <textarea class="mdl-textfield__input" rows="3"
                                          id="notes" name="notes"
                                          placeholder="<?php echo $isView && empty($user->getNotes()) ? '—' : ''; ?>"
                                          maxlength="1000" <?php
                                echo $_getvar('readonly'); ?>><?php
                                    echo htmlspecialchars((string)$user->getNotes(), ENT_QUOTES); ?></textarea>
                                <label class="mdl-textfield__label"
                                       for="notes"><?php
                                    echo __('Notes'); ?></label>
                            </div>
                        </td>
                    </tr>

                    <?php
                    if (!$detailsOnly && $_getvar('customFields')): ?>
                        <?php
                        echo $_render('common', 'aux-customfields'); ?>
                    <?php
                    endif; ?>

                    </tbody>
                </table>
            </div>

            <?php if (!$detailsOnly): ?>
            <div class="mdl-tabs__panel" id="options-panel">
                <table class="popup-data">
                    <tbody>
                    <tr>
                        <td>
                            <ul class="user-list-action mdl-list">
                                <?php
                                if (($_getvar('canEditUserRoles') ?? $_getvar('ctx_userIsAdminApp')) || $_getvar('isDemo')): ?>
                                    <li class="mdl-list__item mdl-list__item--two-line">
                                        <?php if (!$isView): ?>
                                            <div class="mdl-switch__box">
                                                <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                                       for="adminapp_enabled">
                                                    <input type="checkbox"
                                                           id="adminapp_enabled"
                                                           class="mdl-switch__input"
                                                           name="adminapp_enabled" <?php
                                                    echo $user->isAdminApp() ? 'checked' : ' '; ?> <?php
                                                    echo $_getvar('disabled'); ?>/>
                                                </label>
                                            </div>
                                        <?php endif; ?>

                                        <span class="mdl-list__item-primary-content">
                                            <span><?php
                                                echo __('Application Admin'); ?></span>
                                            <?php if ($isView): ?>
                                                <span class="sp-readonly-value"><?php
                                                    echo $user->isAdminApp() ? __('Yes') : __('No'); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="mdl-list__item-sub-title">
                                                    <?php
                                                    echo __('Application administrator'); ?>
                                                </span>
                                            <?php endif; ?>
                                        </span>
                                    </li>

                                    <li class="mdl-list__item mdl-list__item--two-line">
                                        <?php if (!$isView): ?>
                                            <div class="mdl-switch__box">
                                                <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                                       for="adminacc_enabled">
                                                    <input type="checkbox"
                                                           id="adminacc_enabled"
                                                           class="mdl-switch__input"
                                                           name="adminacc_enabled" <?php
                                                    echo $user->isAdminAcc() ? 'checked' : ' '; ?> <?php
                                                    echo $_getvar('disabled'); ?>/>
                                                </label>
                                            </div>
                                        <?php endif; ?>

                                        <span class="mdl-list__item-primary-content">
                                            <span><?php
                                                echo __('Accounts Admin'); ?></span>
                                            <?php if ($isView): ?>
                                                <span class="sp-readonly-value"><?php
                                                    echo $user->isAdminAcc() ? __('Yes') : __('No'); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="mdl-list__item-sub-title">
                                                    <?php
                                                    echo __('Accounts administrator'); ?>
                                                </span>
                                            <?php endif; ?>
                                        </span>
                                    </li>
                                <?php
                                endif; ?>

                                <?php
                                if ($_getvar('mailEnabled')): ?>
                                    <li class="mdl-list__item mdl-list__item--two-line">
                                        <div class="mdl-switch__box">
                                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                                   for="changepass_enabled">
                                                <input type="checkbox"
                                                       id="changepass_enabled"
                                                       class="mdl-switch__input"
                                                       name="changepass_enabled" <?php
                                                echo $user->isChangePass() ? 'checked' : ' '; ?> <?php
                                                echo $_getvar('disabled'); ?>/>
                                            </label>
                                        </div>

                                        <span class="mdl-list__item-primary-content">
                                            <span><?php
                                                echo __('Password Change'); ?></span>
                                            <span class="mdl-list__item-sub-title">
                                                <?php
                                                echo __('Force password change'); ?>
                                            </span>
                                        </span>
                                    </li>
                                <?php
                                endif; ?>

                                <li class="mdl-list__item mdl-list__item--two-line">
                                    <?php if (!$isView): ?>
                                        <div class="mdl-switch__box">
                                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                                   for="disabled">
                                                <input type="checkbox" id="disabled"
                                                       class="mdl-switch__input"
                                                       name="disabled" <?php
                                                echo $user->isDisabled() ? 'checked' : ' '; ?> <?php
                                                echo $_getvar('disabled'); ?>/>
                                            </label>
                                        </div>
                                    <?php endif; ?>

                                    <span class="mdl-list__item-primary-content">
                                        <span><?php
                                            echo __('Disabled'); ?></span>
                                        <?php if ($isView): ?>
                                            <span class="sp-readonly-value"><?php
                                                echo $user->isDisabled() ? __('Yes') : __('No'); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="mdl-list__item-sub-title"></span>
                                        <?php endif; ?>
                                    </span>
                                </li>
                            </ul>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php
            if ($isView): ?>
                <div class="mdl-tabs__panel" id="details-panel">
                    <table class="popup-data">
                        <tbody>
                        <tr>
                            <td class="descField"><?php
                                echo __('Logins'); ?></td>
                            <td class="valField">
                                <span class="sp-readonly-value sp-tabular"><?php
                                    echo $user->getLoginCount(); ?></span>
                            </td>
                        </tr>

                        <tr>
                            <td class="descField"><?php
                                echo __('Last login'); ?></td>
                            <td class="valField">
                                <span class="sp-readonly-value sp-tabular"><?php
                                    echo $user->getLastLogin() ?: '—'; ?></span>
                            </td>
                        </tr>

                        <tr>
                            <td class="descField"><?php
                                echo __('Last Modification'); ?></td>
                            <td class="valField">
                                <span class="sp-readonly-value sp-tabular"><?php
                                    echo $user->getLastUpdate() ?: '—'; ?></span>
                            </td>
                        </tr>

                        <tr>
                            <td class="descField"><?php
                                echo __('User master password updated (UTC)'); ?></td>
                            <td class="valField">
                                <span class="sp-readonly-value sp-tabular"><?php
                                    echo $user->getLastUpdateMPass()
                                        ? gmdate('Y-m-d H:i:s', $user->getLastUpdateMPass())
                                        : '—'; ?></span>
                            </td>
                        </tr>

                        <tr>
                            <td class="descField"><?php
                                echo __('Used in'); ?></td>
                            <td class="valField">
                                <?php $usage = $_getvar('usage'); ?>
                                <?php if ($usage === []): ?>
                                    <span class="sp-readonly-value">—</span>
                                <?php else: ?>
                                    <div class="list-wrap">
                                        <ul class="mdl-list">
                                            <?php
                                            foreach ($usage as $item): ?>
                                                <li class="mdl-list__item"
                                                    title="<?php
                                                    echo $item->ref; ?>">
                                                    <span class="mdl-list__item-primary-content">
                                                    <i class="material-icons mdl-list__item-icon"><?php
                                                        echo $item->icon; ?></i>
                                                        <?php
                                                        printf(
                                                            '%s: %s',
                                                            $item->ref,
                                                            htmlspecialchars((string)$item->name, ENT_QUOTES) ?: $item->id
                                                        ); ?>
                                                    </span>
                                                </li>
                                            <?php
                                            endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>

                        </tbody>
                    </table>
                </div>
            <?php
            endif; ?>

            <?php if (!$detailsOnly): ?>
            <input type="hidden" name="isLdap"
                   value="<?php
                   echo $user->isLdap() ? '1' : '0'; ?>"/>
            <?php endif; ?>
            <input type="hidden" name="isAjax" value="1">
        </form>
    </div>

    <div class="action-in-box sp-dialog-footer">
        <?php if ($isView): ?>
            <button type="button"
                    class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                <?php echo __('Close'); ?>
            </button>
        <?php else: ?>
            <button type="button"
                    class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                <?php echo __('Cancel'); ?>
            </button>
            <button type="submit"
                    form="frmUsers"
                    class="mdl-button mdl-js-button sp-btn-primary <?php
                    echo $icons->save()->getClassButton(); ?>"
                    title="<?php
                    echo $icons->save()->getTitle(); ?>">
                <?php echo __('Save'); ?>
            </button>
        <?php endif; ?>
    </div>
</div>
