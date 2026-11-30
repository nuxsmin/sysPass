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

use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;

use function SP\__;

/**
 * @var callable $_getvar
 * @var ThemeIconsInterface $icons
 * @var AccountView $accountView
 * @var AccountPermission $accountAcl
 * @var ConfigDataInterface $configData
 */
$accountView = $_getvar('accountData');
$accountAcl = $_getvar('accountAcl');
$titleData = $_getvar('title', []);
$accountName = trim((string)$accountView->getName());
$clientName = trim((string)$accountView->getClientName());
$accountUrl = trim((string)$accountView->getUrl());
$accountLogin = trim((string)$accountView->getLogin());

$urlScheme = $accountUrl !== '' ? strtolower((string)parse_url($accountUrl, PHP_URL_SCHEME)) : '';
$isLinkableUrl = $accountUrl !== ''
    && in_array($urlScheme, ['http', 'https'], true)
    && filter_var($accountUrl, FILTER_VALIDATE_URL) !== false;
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
?>

<div class="data-container sp-account-page sp-account-editpass-page">
    <div id="title" class="<?php
    echo $escape((string)($titleData['class'] ?? 'titleNormal')); ?>">
        <i class="material-icons" aria-hidden="true"><?php
            echo $escape((string)($titleData['icon'] ?? '')); ?></i>
        <h1><?php
            echo $escape((string)($titleData['name'] ?? '')); ?></h1>
    </div>

    <section class="sp-account-context"
             aria-label="<?php echo $escape(__('Account')); ?>">
        <dl class="sp-account-context__list">
            <div class="sp-account-context__item">
                <dt class="sp-account-context__label"><?php echo __('Name'); ?></dt>
                <dd class="sp-account-context__value"><?php
                    echo $accountName !== '' ? $escape($accountName) : '—'; ?></dd>
            </div>
            <div class="sp-account-context__item">
                <dt class="sp-account-context__label"><?php echo __('Client'); ?></dt>
                <dd class="sp-account-context__value"><?php
                    echo $clientName !== '' ? $escape($clientName) : '—'; ?></dd>
            </div>
            <div class="sp-account-context__item">
                <dt class="sp-account-context__label"><?php echo __('URL / IP'); ?></dt>
                <dd class="sp-account-context__value">
                    <?php if ($isLinkableUrl): ?>
                        <a href="<?php echo $escape($accountUrl); ?>"
                           target="_blank"
                           rel="noopener noreferrer"><?php
                            echo $escape($accountUrl); ?></a>
                    <?php elseif ($accountUrl !== ''): ?>
                        <?php echo $escape($accountUrl); ?>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </dd>
            </div>
            <div class="sp-account-context__item">
                <dt class="sp-account-context__label"><?php echo __('User'); ?></dt>
                <dd class="sp-account-context__value"><?php
                    echo $accountLogin !== '' ? $escape($accountLogin) : '—'; ?></dd>
            </div>
        </dl>
    </section>

    <form method="post" name="editpass" id="frmEditPass" class="form-action"
          data-onsubmit="account/save"
          data-action-route="<?php
          echo htmlspecialchars((string)$_getvar('formRoute', ''), ENT_QUOTES); ?>"
          data-item-id="<?php
          echo htmlspecialchars((string)$_getvar('accountId', ''), ENT_QUOTES); ?>"
          data-hash="">
        <div class="sp-account-editpass__fields">
            <div class="sp-flow-field">
                <div class="form-control">
                    <div class="mdl-textfield mdl-js-textfield">
                        <label class="mdl-textfield__label"
                               for="password"><?php
                            echo __('Password'); ?></label>
                        <input id="password" name="password" type="password"
                               required
                               class="mdl-textfield__input passwordfield__input"
                               maxlength="255"
                               autocomplete="new-password"
                               aria-describedby="password-error">
                    </div>
                </div>
                <div id="password-error"
                     class="sp-field-error sp-password-required-error"
                     data-required-msg="<?php echo htmlspecialchars(__('Required'), ENT_QUOTES); ?>"
                     role="alert"
                     aria-live="polite"
                     hidden></div>
            </div>

            <div class="sp-flow-field sp-account-editpass__field--repeat">
                <div class="mdl-textfield mdl-js-textfield">
                    <label class="mdl-textfield__label"
                           for="password_repeat"><?php
                        echo __('Password (repeat)'); ?></label>
                    <input id="password_repeat" name="password_repeat"
                           type="password" required
                           class="mdl-textfield__input"
                           maxlength="255"
                           autocomplete="new-password"
                           aria-describedby="password-repeat-error"
                           data-mismatch-msg="<?php echo htmlspecialchars(__('Passwords do not match'), ENT_QUOTES); ?>"
                           data-required-msg="<?php echo htmlspecialchars(__('Required'), ENT_QUOTES); ?>">
                </div>
                <div id="password-repeat-error"
                     class="sp-field-error sp-password-match-error"
                     data-required-msg="<?php echo htmlspecialchars(__('Required'), ENT_QUOTES); ?>"
                     role="alert"
                     aria-live="polite"
                     hidden></div>
            </div>

            <?php if ($configData->isAccountExpireEnabled()): ?>
                <div class="sp-flow-field">
                    <div class="form-control sp-account-editpass__date-control">
                        <div class="mdl-textfield mdl-js-textfield">
                            <label class="mdl-textfield__label"
                                   for="password_date_expire"><?php
                                echo __('Password Expiry Date'); ?></label>
                            <input id="password_date_expire"
                                   name="password_date_expire" type="date"
                                   class="mdl-textfield__input password-datefield__input"
                                   value="<?php
                                   echo htmlspecialchars((string)$_getvar('accountPassDateChange', ''), ENT_QUOTES); ?>"
                                   data-dst-unix="password_date_expire_unix">
                            <input type="hidden"
                                   name="password_date_expire_unix" value="">
                        </div>
                        <button type="button"
                                class="sp-datepicker-trigger sp-password-toggle btn-action"
                                aria-label="<?php echo htmlspecialchars(__('Select date'), ENT_QUOTES); ?>"
                                title="<?php echo htmlspecialchars(__('Select date'), ENT_QUOTES); ?>">
                            <i class="material-icons" aria-hidden="true">date_range</i>
                        </button>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <input type="hidden" name="isAjax" value="1">

        <div class="item-actions sp-account-editpass__actions">
            <ul>
                <li>
                    <button id="btnBack" type="button"
                            class="btn-back mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                            echo htmlspecialchars($icons->back()->getClassButton(), ENT_QUOTES); ?>"
                            aria-label="<?php echo htmlspecialchars(__('Back'), ENT_QUOTES); ?>"
                            title="<?php echo htmlspecialchars(__('Back'), ENT_QUOTES); ?>">
                        <i class="material-icons" aria-hidden="true"><?php
                            echo htmlspecialchars($icons->back()->getIcon(), ENT_QUOTES); ?></i>
                    </button>
                </li>
                <li>
                    <button id="btnSave" name="btnSave" type="submit"
                            form="frmEditPass"
                            class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                            echo htmlspecialchars($icons->save()->getClassButton(), ENT_QUOTES); ?>"
                            aria-label="<?php echo htmlspecialchars(__('Save'), ENT_QUOTES); ?>"
                            title="<?php echo htmlspecialchars(__('Save'), ENT_QUOTES); ?>">
                        <i class="material-icons" aria-hidden="true"><?php
                            echo htmlspecialchars($icons->save()->getIcon(), ENT_QUOTES); ?></i>
                    </button>
                </li>
            </ul>
        </div>
    </form>
</div>

