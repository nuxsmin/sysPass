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
 * @var Client $client
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Client\Models\Client;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$client = $_getvar('client');
$route = $_getvar('route', '');
?>

<div id="box-popup">
    <h2 class="center">
        <?php echo $_getvar('header'); ?>
        <?php if ($route): ?>
            <button type="button" class="btn-popup-close mdl-button mdl-js-button mdl-button--icon"
                    aria-label="<?php echo htmlspecialchars(__('Close'), ENT_QUOTES); ?>">
                <i class="material-icons" aria-hidden="true">close</i>
            </button>
        <?php else: ?>
            <i class="btn-popup-close material-icons">close</i>
        <?php endif; ?>
    </h2>

    <form method="post" name="frmClients" id="frmClients" class="form-action"
          data-onsubmit="appMgmt/save"
          data-action-route="<?php
          echo $route; ?>"
          data-hash="">
        <table class="popup-data">
            <tbody>
            <tr>
                <td class="descField"><?php
                    echo __('Name'); ?></td>
                <td class="valField">
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="name" name="name" type="text" required
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="50"
                               value="<?php
                               echo htmlspecialchars($client->getName(), ENT_QUOTES); ?>">
                        <label class="mdl-textfield__label"
                               for="name"><?php
                            echo __('Client name'); ?></label>
                    </div>
                </td>
            </tr>

            <tr>
                <td class="descField"><?php
                    echo __('Description'); ?></td>
                <td class="valField">
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="description" name="description" type="text"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="50"
                               value="<?php
                               echo htmlspecialchars($client->getDescription(), ENT_QUOTES); ?>">
                        <label class="mdl-textfield__label"
                               for="description"><?php
                            echo __('Client description'); ?></label>
                    </div>
                </td>
            </tr>

            <tr>
                <td class="descField"></td>
                <td class="valField">
                    <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                           for="isglobal">
                        <input type="checkbox" id="isglobal" aria-describedby="client-visibility-description"
                               class="mdl-switch__input mdl-color-text--indigo-400"
                               name="isglobal" <?php
                        echo $client->getIsGlobal() ? 'checked' : ' '; ?>/>
                        <span class="mdl-switch__label"><?php
                            echo __('Global'); ?></span>
                    </label>
                    <p id="client-visibility-description" class="sp-field-hint"><?= htmlspecialchars(__(
                        'Global clients and clients without accounts can appear in account selectors for all users. Other clients are visible to users who can access one of their accounts. Account permissions still apply.'
                    ), ENT_QUOTES) ?></p>
                </td>
            </tr>

            <?php
            if ($_getvar('customFields')): ?>
                <?php
                include $this->includeTemplate('aux-customfields', 'common'); ?>
            <?php
            endif; ?>
            </tbody>
        </table>

        <input type="hidden" name="isAjax" value="1">
    </form>
    <?php
    if (!$route): ?>
        <div class="action-in-box">
            <button
                    class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                    echo $icons->save()->getClassButton(); ?>"
                    form="frmClients"
                    title="<?php
                    echo $icons->save()->getTitle(); ?>">
                <i class="material-icons"><?php
                    echo $icons->save()->getIcon(); ?></i>
            </button>
        </div>
    <?php
    else: ?>
        <div class="action-in-box sp-dialog-footer">
            <button type="button" class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                <?php echo __('Cancel'); ?>
            </button>
            <button type="submit" form="frmClients" class="mdl-button mdl-js-button sp-btn-primary">
                <?php echo __('Save'); ?>
            </button>
        </div>
        <div role="status" data-metadata-save-status
             data-pending-message="<?php echo htmlspecialchars(__('Please, wait while the process is running'), ENT_QUOTES); ?>"></div>
        <div class="sp-field-error" role="alert" tabindex="-1" data-metadata-save-error hidden></div>
    <?php
    endif; ?>
</div>
