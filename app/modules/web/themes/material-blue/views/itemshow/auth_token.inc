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
 * @var  AuthToken $authToken
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Auth\Models\AuthToken;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$authToken = $_getvar('authToken');
$isView = (bool)$_getvar('isView');
?>
<div id="box-popup" class="sp-auth-token-dialog" aria-labelledby="auth-token-title">
    <h2 class="center">
        <span id="auth-token-title"><?php echo $_getvar('header'); ?></span>
        <button type="button" class="btn-popup-close mdl-button mdl-js-button mdl-button--icon"
                aria-label="<?php echo htmlspecialchars(__('Close'), ENT_QUOTES); ?>">
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </h2>

    <form method="post" name="frmTokens" id="frmTokens" class="form-action"
          data-onsubmit="appMgmt/save"
          data-action-route="<?php
          echo $_getvar('route', ''); ?>"
          data-unconfirmed-message="<?php
          echo htmlspecialchars(__('The save could not be confirmed. Check the authorization before trying again.'), ENT_QUOTES); ?>"
          data-hash="">
        <table class="popup-data">
            <tbody>
            <tr>
                <td class="descField"><label for="selUsers"><?php echo __('User'); ?></label></td>
                <td class="valField">
                    <div class="lowres-title"><?php
                        echo __('User'); ?></div>

                    <select id="selUsers" name="users" class="select-box sp-selectize-accessible"
                            required <?php
                    echo $_getvar('disabled'); ?>>
                        <option value=""><?php
                            echo __('Select User'); ?></option>
                        <?php
                        /** @var SelectItem $user */
                        foreach ($_getvar('users') as $user): ?>
                            <option value="<?php
                            echo $user->getId(); ?>" <?php
                            echo $user->isSelected() ? 'selected' : ''; ?>><?php
                                printf(
                                    '%s (%s)',
                                    htmlspecialchars($user->getName(), ENT_QUOTES),
                                    htmlspecialchars($user->getItemProperty('login'), ENT_QUOTES)
                                ); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <td class="descField"><label for="selActions"><?php echo __('Action'); ?></label></td>
                <td class="valField">
                    <div class="lowres-title"><?php
                        echo __('Action'); ?></div>

                    <select id="selActions" name="actions"
                            class="select-box sp-selectize-accessible"
                            required <?php
                    echo $_getvar('disabled'); ?>>
                        <option value=""><?php
                            echo __('Select Action'); ?></option>
                        <?php
                        /** @var SelectItem $action */
                        foreach ($_getvar('actions') as $action): ?>
                            <option value="<?php
                            echo $action->getId(); ?>" <?php
                            echo $action->isSelected() ? 'selected' : ''; ?>><?php
                                echo htmlspecialchars($action->getName(), ENT_QUOTES); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
            <?php
            if (!$isView): ?>
                <tr>
                    <td class="descField"><?php
                        echo __('Password'); ?></td>
                    <td class="valField">
                        <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                            <input id="pass" name="pass" type="password"
                                   class="mdl-textfield__input mdl-color-text--indigo-400 passwordfield__no-pki"
                                   autocomplete="new-password" aria-describedby="auth-token-password-help" maxlength="50">
                            <label class="mdl-textfield__label"
                                   for="pass"><?php
                                echo __('Password'); ?></label>
                        </div>
                        <p id="auth-token-password-help" class="sp-auth-token-help"><?php
                            echo __('Set the API password for actions that require one. Refresh requires a password.'); ?></p>
                    </td>
                </tr>
                <tr>
                    <td class="descField"><?php
                        echo __('Expiration Date'); ?></td>
                    <td class="valField">
                        <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                            <input id="expire_date" name="expire_date" type="date"
                                   class="mdl-textfield__input mdl-color-text--indigo-400"
                                   aria-describedby="auth-token-expiry-help"
                                   value="<?php
                                   echo htmlspecialchars((string)$_getvar('expireDateValue', ''), ENT_QUOTES); ?>"
                                   max="<?php
                                   echo htmlspecialchars((string)$_getvar('maxExpireDateValue', ''), ENT_QUOTES); ?>">
                            <label class="mdl-textfield__label"
                                   for="expire_date"><?php
                                printf(
                                    __('Expiration Date (default: %d days)'),
                                    (int)$_getvar('defaultTokenDays', 90)
                                ); ?></label>
                        </div>
                        <p id="auth-token-expiry-help" class="sp-auth-token-help"><?php
                            echo __('A new expiry must be in the future. New dates are calculated in 24-hour increments from submission.'); ?></p>
                        <input type="hidden" name="expire_date_initial"
                               value="<?php
                               echo htmlspecialchars((string)$_getvar('expireDateInitial', '__new__'), ENT_QUOTES); ?>">
                    </td>
                </tr>
                <tr>
                    <td class="descField"><?php
                        echo __('Options'); ?></td>
                    <td class="valField">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="refreshtoken"
                               title="<?php
                               echo __('Refresh Authorization'); ?>">
                            <input type="checkbox" id="refreshtoken"
                                   class="mdl-switch__input mdl-color-text--indigo-400"
                                   name="refreshtoken" aria-describedby="auth-token-refresh-help"/>
                            <span class="mdl-switch__label"><?php
                                echo __('Refresh Authorization'); ?></span>
                        </label>
                        <p id="auth-token-refresh-help" class="sp-auth-token-help"><?php
                            echo __('On edit, refreshing replaces this token immediately. Update clients that use the previous token.'); ?></p>
                        <?php
                        if ($_getvar('isAdminApp')): ?>
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="no_expiry"
                                   title="<?php
                                   echo __('No Expiration'); ?>">
                                <input type="checkbox" id="no_expiry"
                                       class="mdl-switch__input mdl-color-text--indigo-400"
                                       name="no_expiry" aria-describedby="auth-token-no-expiry-help" <?php
                                echo $_getvar('isNoExpiry') ? 'checked' : ''; ?>/>
                                <span class="mdl-switch__label"><?php
                                    echo __('No Expiration'); ?></span>
                            </label>
                            <p id="auth-token-no-expiry-help" class="sp-auth-token-help"><?php
                                echo __('The token has no expiry date. Leave the date unchanged or blank.'); ?></p>
                        <?php
                        endif; ?>
                    </td>
                </tr>
            <?php
            else: ?>
                <tr>
                    <td class="descField"><?php
                        echo __('Token'); ?></td>
                    <td class="valField">
                        <div class="lowres-title"><?php
                            echo __('Token'); ?></div>

                        <?php
                        echo '***'; ?>
                    </td>
                </tr>
                <tr>
                    <td class="descField"><?php
                        echo __('Expiration'); ?></td>
                    <td class="valField">
                        <div class="lowres-title"><?php
                            echo __('Expiration'); ?></div>

                        <?php
                        echo htmlspecialchars((string)$_getvar('expireDateDisplay', ''), ENT_QUOTES); ?>
                    </td>
                </tr>
            <?php
            endif; ?>
            </tbody>
        </table>

        <input type="hidden" name="isAjax" value="1">
    </form>
    <?php if ($isView): ?>
        <div class="action-in-box sp-dialog-footer">
            <button type="button"
                    class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                <?php echo __('Close'); ?>
            </button>
        </div>
    <?php else: ?>
        <div class="action-in-box sp-dialog-footer">
            <button type="button" class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                <?php echo __('Cancel'); ?>
            </button>
            <button type="submit"
                    class="mdl-button mdl-js-button sp-btn-primary"
                    form="frmTokens"
                    title="<?php
                    echo $icons->save()->getTitle(); ?>">
                <?php echo __('Save'); ?>
            </button>
        </div>
        <div role="status" data-authorization-save-status
             data-pending-message="<?php echo htmlspecialchars(__('Please, wait while the process is running'), ENT_QUOTES); ?>"></div>
        <div class="sp-field-error" role="alert" tabindex="-1" data-authorization-save-error hidden></div>
    <?php endif; ?>
</div>
