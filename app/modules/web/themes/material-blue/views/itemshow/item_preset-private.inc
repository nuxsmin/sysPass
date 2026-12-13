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
 * @var AccountPrivate $private
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$private = $_getvar('private');
?>

<table class="popup-data">
    <tbody>
    <tr>
        <td class="descField"></td>
        <td class="valField">
            <ul class="private-account-list-action mdl-list">
                <li class="mdl-list__item mdl-list__item--two-line">
                    <div class="mdl-switch__box">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="private_user_enabled">
                            <input type="checkbox" id="private_user_enabled"
                                   class="mdl-switch__input"
                                   name="private_user_enabled"
                                   aria-labelledby="private_user_enabled-label"
                                   aria-describedby="private_user_enabled-description"
                                   <?= $private->isPrivateUser() ? 'checked' : '' ?> <?= $_getvar('disabled') ?>/>
                        </label>
                    </div>

                    <span class="mdl-list__item-primary-content">
                        <span id="private_user_enabled-label"><?= __('Private Account') ?></span>
                        <span class="mdl-list__item-sub-title" id="private_user_enabled-description">
                            <?= __('The account is visible only to its owner. Administrators must also meet this condition.') ?>
                        </span>
                    </span>
                </li>

                <li class="mdl-list__item mdl-list__item--two-line">
                    <div class="mdl-switch__box">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                               for="private_group_enabled">
                            <input type="checkbox" id="private_group_enabled"
                                   class="mdl-switch__input"
                                   name="private_group_enabled"
                                   aria-labelledby="private_group_enabled-label"
                                   aria-describedby="private_group_enabled-description"
                                   <?= $private->isPrivateGroup() ? 'checked' : '' ?> <?= $_getvar('disabled') ?>/>
                        </label>
                    </div>

                    <span class="mdl-list__item-primary-content">
                        <span id="private_group_enabled-label"><?= __('Private Account for Group') ?></span>
                        <span class="mdl-list__item-sub-title" id="private_group_enabled-description">
                            <?= __('The account is visible only to users whose primary group matches the account’s group. Administrators must also meet this condition.') ?>
                            <?= __('When both privacy settings are enabled, both conditions apply.') ?>
                        </span>
                    </span>
                </li>
            </ul>
        </td>
    </tr>
    </tbody>
</table>
