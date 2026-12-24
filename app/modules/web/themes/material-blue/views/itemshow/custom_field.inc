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
 * @var CustomFieldDefinition $field
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\CustomField\Models\CustomFieldDefinition;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\CustomFields;

use function SP\__;

$field = $_getvar('field');
$route = $_getvar('route', '');
?>

<div id="box-popup" class="sp-custom-field-dialog" aria-labelledby="custom-field-title">
    <h2 class="center">
        <span id="custom-field-title"><?php echo $_getvar('header'); ?></span>
        <button type="button" class="btn-popup-close mdl-button mdl-js-button mdl-button--icon"
                aria-label="<?php echo htmlspecialchars(__('Close'), ENT_QUOTES); ?>">
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </h2>

    <form method="post" name="frmCustomFields" id="frmCustomFields"
          class="form-action"
          data-onsubmit="appMgmt/save"
          data-action-route="<?php echo $route; ?>"
          data-unconfirmed-message="<?php
          echo htmlspecialchars(__('The save could not be confirmed. Reopen the field and check its saved settings before trying again.'), ENT_QUOTES); ?>"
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
                               echo htmlspecialchars($field->getName(), ENT_QUOTES); ?>">
                        <label class="mdl-textfield__label"
                               for="name"><?php
                            echo __('Field name'); ?></label>
                    </div>
                </td>
            </tr>
            <tr>
                <td class="descField"><?php
                    echo __('Type'); ?></td>
                <td class="valField">
                    <div class="lowres-title"><?php
                        echo __('Type'); ?></div>

                    <select name="type" id="sel-type" size="1"
                            class="select-box">
                        <?php
                        /** @var SelectItem $type */
                        foreach ($_getvar('types') as $type): ?>
                            <option
                                    value='<?php
                                    echo $type->getId(); ?>' <?php
                            echo ($type->getId() === $field->getTypeId()) ? 'selected' : ''; ?>><?php
                                echo htmlspecialchars(CustomFields::getTypeLabel(
                                    $type->getName(),
                                    $type->getItemProperty('text')
                                ), ENT_QUOTES); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <td class="descField"><?php
                    echo __('Module'); ?></td>
                <td class="valField">
                    <div class="lowres-title"><?php
                        echo __('Module'); ?></div>

                    <select name="module" id="sel-module" size="1"
                            class="select-box">
                        <?php
                        /** @var SelectItem $module */
                        foreach ($_getvar('modules') as $module): ?>
                            <option
                                    value='<?php
                                    echo $module->getId(); ?>' <?php
                            echo $module->isSelected() ? 'selected' : ''; ?>><?php
                                echo $module->getName(); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <td class="descField"><?php
                    echo __('Help Text'); ?></td>
                <td class="valField">
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="help" name="help" type="text"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               value="<?php
                               echo $field->getHelp(); ?>">
                        <label class="mdl-textfield__label"
                               for="help"><?php
                            echo __('Field\'s help'); ?></label>
                    </div>
                </td>
            </tr>
            <tr>
                <td class="descField"></td>
                <td class="valField">
                    <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                           for="required">
                        <input type="checkbox" id="required"
                               class="mdl-switch__input mdl-color-text--indigo-400"
                               name="required"
                               aria-describedby="custom-field-required-help"
                            <?php
                            echo $field->getRequired() ? 'checked' : ''; ?>/>
                        <span class="mdl-switch__label"><?php
                            echo __('Required'); ?></span>
                    </label>
                    <p class="sp-custom-field-help" id="custom-field-required-help"><?php
                        echo htmlspecialchars(__('Supported inputs require a value when editing an item in the selected module. Changing this switch alone leaves existing values unchanged.'), ENT_QUOTES); ?></p>
                </td>
            </tr>
            <tr>
                <td class="descField"></td>
                <td class="valField">
                    <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                           for="encrypted">
                        <input type="checkbox" id="encrypted"
                               class="mdl-switch__input mdl-color-text--indigo-400"
                               aria-describedby="custom-field-encrypted-help"
                               name="encrypted" <?php
                        echo $field->getIsEncrypted() ? 'checked' : ''; ?>/>
                        <span class="mdl-switch__label"><?php
                            echo __('Encrypted'); ?></span>
                    </label>
                    <p class="sp-custom-field-help" id="custom-field-encrypted-help"><?php
                        echo htmlspecialchars(__('This setting controls encryption the next time a value is written in the selected module. Changing this switch alone keeps the storage format of existing values.'), ENT_QUOTES); ?></p>
                </td>
            </tr>
            </tbody>
        </table>

        <input type="hidden" name="isAjax" value="1">
        <?php if ($route !== ''): ?>
            <div class="action-in-box sp-dialog-footer">
                <button type="button" class="btn-popup-close mdl-button mdl-js-button sp-btn-secondary">
                    <?php echo __('Cancel'); ?>
                </button>
                <button type="submit" class="mdl-button mdl-js-button sp-btn-primary">
                    <?php echo __('Save'); ?>
                </button>
            </div>
        <?php else: ?>
            <div class="action-in-box">
                <button type="submit"
                        class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                        echo $icons->save()->getClassButton(); ?>"
                        title="<?php echo $icons->save()->getTitle(); ?>">
                    <i class="material-icons" aria-hidden="true"><?php echo $icons->save()->getIcon(); ?></i>
                </button>
            </div>
        <?php endif; ?>
    </form>
</div>
