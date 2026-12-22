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

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/** @var callable $_getvar */
/** @var TemplateInterface $this */
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div id="box-pub-noheader">
    <?php include $this->includePartial('auth-brand'); ?>
    <main id="box-login" class="box-form sp-panel round" aria-labelledby="reset-title">
        <h1 id="reset-title" class="sp-auth-title"><?= $escape(__('Reset password')) ?></h1>
        <form id="frmUserPassReset" action="" method="post" class="form-action"
              data-onsubmit="user/passreset" data-action-route="userPassReset/saveReset">
            <fieldset id="box-data">
                <div class="form-control">
                    <div class="mdl-textfield mdl-js-textfield">
                        <label class="mdl-textfield__label" for="password"><?= $escape(__('Password')) ?></label>
                        <input id="password" name="password" type="password" required
                               class="mdl-textfield__input passwordfield__input" maxlength="255" autocomplete="new-password">
                    </div>
                </div>
                <div class="form-control">
                    <div class="mdl-textfield mdl-js-textfield">
                        <label class="mdl-textfield__label" for="password_repeat"><?= $escape(__('Password (repeat)')) ?></label>
                        <input id="password_repeat" name="password_repeat" type="password" required
                               class="mdl-textfield__input" maxlength="255" autocomplete="new-password">
                    </div>
                </div>
                <input type="hidden" name="hash" value="<?= $escape($_getvar('hash')) ?>">
                <input type="hidden" name="isAjax" value="1">
            </fieldset>
            <div class="sp-auth-actions">
                <button id="btnChange" type="submit"
                        class="mdl-button mdl-js-button mdl-js-ripple-effect mdl-button--colored sp-btn-primary sp-auth-primary">
                    <?= $escape(__('Change')) ?>
                </button>
            </div>
        </form>
        <div id="box-actions">
            <a href="index.php"><?= $escape(__('Back to sign in')) ?></a>
        </div>
    </main>
</div>
