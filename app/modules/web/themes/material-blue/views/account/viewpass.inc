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

use SP\Domain\Core\UI\ThemeIconsInterface;

use function SP\__;

/**
 * @var callable $_getvar
 * @var ThemeIconsInterface $icons
 */
?>
<div id="box-popup" class="box-password-view sp-account-password-reveal" <?php if ($_getvar('isImage')): ?>
     aria-describedby="password-reveal-image-help"<?php endif; ?>>
    <h2 class="center"><?php
        echo $_getvar('header'); ?>&nbsp;
        <?php
        if ($_getvar('isLinked')): ?>
            <i title="<?php
            echo __('Linked Account'); ?>"
               class="material-icons"><?php
                echo $icons->publicLink()->getIcon(); ?></i>
        <?php
        endif; ?>
    </h2>
    <?php if ($_getvar('isImage')): ?>
        <div class="password-reveal-row">
            <div class="dialog-user-text">
                <img src="data:image/png;base64,<?= $_getvar('login') ?>"
                     alt="<?= htmlspecialchars(__('User'), ENT_QUOTES) ?>">
            </div>
        </div>
        <div class="password-reveal-row">
            <div class="dialog-pass-text">
                <img src="data:image/png;base64,<?= $_getvar('pass') ?>"
                     alt="<?= htmlspecialchars(__('Password'), ENT_QUOTES) ?>">
            </div>
        </div>
        <p id="password-reveal-image-help">
            <?= __('Use the account’s Copy Password action to copy the password.') ?>
        </p>
    <?php else: ?>
        <?php $copyUsername = htmlspecialchars(__('Copy Username'), ENT_QUOTES); ?>
        <?php $copyPassword = htmlspecialchars(__('Copy Password'), ENT_QUOTES); ?>
        <div class="password-reveal-row">
            <div class="dialog-text dialog-user-text"><?= htmlspecialchars((string)$_getvar('login')) ?></div>
            <button type="button" class="dialog-clip-button mdl-button mdl-js-button mdl-js-ripple-effect"
                    title="<?= $copyUsername ?>" aria-label="<?= $copyUsername ?>"
                    data-clipboard-target=".dialog-user-text">
                <?= __('User') ?>
                <i class="material-icons" aria-hidden="true"><?= $icons->clipboard()->getIcon() ?></i>
            </button>
        </div>
        <div class="password-reveal-row">
            <div class="dialog-text dialog-pass-text"><?= $_getvar('pass') ?></div>
            <button type="button" class="dialog-clip-button mdl-button mdl-js-button mdl-js-ripple-effect"
                    title="<?= $copyPassword ?>" aria-label="<?= $copyPassword ?>"
                    data-clipboard-target=".dialog-pass-text">
                <?= __('Password') ?>
                <i class="material-icons" aria-hidden="true"><?= $icons->clipboard()->getIcon() ?></i>
            </button>
        </div>
    <?php endif; ?>
    <div class="action-in-box sp-dialog-footer">
        <button type="button" class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
            <?= __('Close') ?>
        </button>
    </div>
</div>
