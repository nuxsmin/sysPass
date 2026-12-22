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
use SP\Modules\Web\Mvc\View\Components\SelectItem;

use function SP\__;

/**
 * @var callable $_getvar
 * @var AccountView $accountView
 * @var AccountPermission $accountAcl
 */

?>

<div id="data-accesses">
    <?php if ($accountAcl->isShowPermission()): ?>
        <h3 class="mdl-typography--subhead"><?php echo htmlspecialchars(__('Explicit assignments'), ENT_QUOTES); ?></h3>
        <p><?php echo htmlspecialchars(
            __('Effective access also depends on ownership, group membership, profile permissions and privacy settings.'),
            ENT_QUOTES
        ); ?></p>
    <?php endif; ?>
    <table class="data">
        <?php if ($accountAcl->isShowPermission()):
            $assignmentGroups = [
                [__('Users'), __('Select Users'), 'other_users', 'otherUsers'],
                [__('Groups'), __('Select Groups'), 'other_usergroups', 'otherUserGroups'],
            ];
            $emptyAssignments = $_getvar('emptyAssignments', []);
            foreach ($assignmentGroups as [$principal, $placeholder, $prefix, $key]): ?>
                <tr>
                    <td class="descField" id="<?php echo $prefix; ?>"><?php echo htmlspecialchars($principal, ENT_QUOTES); ?></td>
                    <td class="valField">
                        <div class="account-permissions" role="group" aria-labelledby="<?php echo $prefix; ?>">
                            <?php foreach (['View' => __('View'), 'Edit' => __('Edit')] as $mode => $label):
                                $id = $prefix . '_' . strtolower($mode);
                                $items = $_getvar($key . $mode, []);
                                ?>
                                <div class="tag-list-box">
                                    <?php if ($_getvar('isView')): ?>
                                        <strong><?php echo htmlspecialchars($label, ENT_QUOTES); ?></strong>
                                        <div class="tags-list-items">
                                            <?php $shown = false;
                                            foreach ($items as $item):
                                                if (!$item->isSelected() || $item->isSkip()) {
                                                    continue;
                                                }
                                                $shown = true;
                                                $name = $item->getName(); ?>
                                                <span class="tag"><?php
                                                    echo htmlspecialchars(trim($name) === '' ? __('Unavailable') : $name, ENT_QUOTES); ?></span>
                                            <?php endforeach;
                                            if (!$shown):
                                                echo htmlspecialchars(
                                                    ($emptyAssignments[$key . $mode] ?? false) ? __('None assigned') : __('Unavailable'),
                                                    ENT_QUOTES
                                                );
                                            endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <label for="<?php echo $id; ?>"><span class="sp-sr-only"><?php
                                            echo htmlspecialchars($principal, ENT_QUOTES); ?> - </span><?php
                                            echo htmlspecialchars($label, ENT_QUOTES); ?></label>
                                        <select id="<?php echo $id; ?>"
                                                aria-label="<?php echo htmlspecialchars($principal . ' - ' . $label, ENT_QUOTES); ?>"
                                                name="<?php echo $id; ?>[]" multiple="multiple"
                                                class="select-box-tags" <?php echo $_getvar('disabled'); ?>>
                                            <option value=""><?php echo htmlspecialchars($placeholder, ENT_QUOTES); ?></option>
                                            <?php foreach ($items as $item):
                                                if ($item->isSkip()) {
                                                    continue;
                                                } ?>
                                                <option value="<?php echo htmlspecialchars((string)$item->getId(), ENT_QUOTES); ?>"
                                                    <?php echo $item->isSelected() ? 'selected' : ''; ?>><?php
                                                    echo htmlspecialchars($item->getName(), ENT_QUOTES); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach;
            if ($_getvar('copyAction')): // Forces an update of permissions when copying from another account
                ?>
                <input type="hidden" name="other_users_view_update" value="1">
                <input type="hidden" name="other_users_edit_update" value="1">
                <input type="hidden" name="other_usergroups_view_update"
                       value="1">
                <input type="hidden" name="other_usergroups_edit_update"
                       value="1">
            <?php
            endif; ?>
        <?php
        endif; ?>

        <?php
        if (!$_getvar('isView')
            && ($_getvar('ctx_userIsAdminApp')
                || $_getvar('ctx_userIsAdminAcc')
                || ($gotData && $_getvar('ctx_userId') === $accountView->getUserId()))
        ): ?>
            <tr>
                <td class="descField"><?php
                    ?><label for="owner_id"><?php echo __('Owner'); ?></label></td>
                <td class="valField">
                    <select id="owner_id" name="owner_id"
                            class="select-box" <?php
                    echo $_getvar('disabled'); ?>>
                        <option value=""><?php
                            echo __('Select User'); ?></option>
                        <?php
                        /** @var SelectItem $user */
                        foreach ($_getvar('users') as $user): ?>
                            <option
                                    value="<?php
                                    echo $user->getId(); ?>"
                                <?php
                                echo $user->isSelected() ? 'selected' : ''; ?>><?php
                                echo htmlspecialchars($user->getName(), ENT_QUOTES); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
        <?php
        endif; ?>

        <?php
        if (!$_getvar('isView')
            && ($_getvar('ctx_userIsAdminApp')
                || $_getvar('ctx_userIsAdminAcc')
                || ($gotData
                    && ($_getvar('ctx_userId') === $accountView->getUserId()
                        || $_getvar('ctx_userGroupId') === $accountView->getUserGroupId())))
        ): ?>
            <tr>
                <td class="descField"><?php
                    ?><label for="main_usergroup_id"><?php echo __('Main Group'); ?></label></td>
                <td class="valField">
                    <select id="main_usergroup_id" name="main_usergroup_id"
                            class="select-box" <?php
                    echo $_getvar('disabled'); ?>>
                        <option value=""><?php
                            echo __('Select Group'); ?></option>
                        <?php
                        /** @var SelectItem $userGroup */
                        foreach ($_getvar('userGroups') as $userGroup): ?>
                            <option
                                    value="<?php
                                    echo $userGroup->getId(); ?>"
                                <?php
                                echo $userGroup->isSelected() ? 'selected' : ''; ?>><?php
                                echo htmlspecialchars($userGroup->getName(), ENT_QUOTES); ?></option>
                        <?php
                        endforeach; ?>
                    </select>
                </td>
            </tr>
        <?php
        endif; ?>

        <?php
        $privacyFields = [];
        if ($_getvar('allowPrivate') === true) {
            $privacyFields['private_enabled'] = [
                __('Private Account'),
                __('Private'),
                $gotData ? $accountView->getIsPrivate() : null,
                $_getvar('privateUserCheck'),
            ];
        }
        if ($_getvar('allowPrivateGroup') === true) {
            $privacyFields['private_group_enabled'] = [
                __('Private Account for Group'),
                __('Private for Group'),
                $gotData ? $accountView->getIsPrivateGroup() : null,
                $_getvar('privateUserGroupCheck'),
            ];
        }
        foreach ($privacyFields as $id => [$title, $label, $stored, $preset]): ?>
            <tr>
                <td class="descField"><?php echo htmlspecialchars($title, ENT_QUOTES); ?></td>
                <td class="valField">
                    <?php if ($_getvar('isView')):
                        [$value, $status] = match ($stored) {
                            1 => ['1', __('Yes')],
                            0 => ['0', __('No')],
                            default => ['unavailable', __('Unavailable')],
                        }; ?>
                        <span id="<?php echo $id; ?>" data-value="<?php echo $value; ?>"><?php
                            echo htmlspecialchars($status, ENT_QUOTES); ?></span>
                    <?php else:
                        $checked = (!$_getvar('copyAction') && $stored) || $preset; ?>
                        <input type="hidden" name="<?php echo $id; ?>" value="0">
                        <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect" for="<?php echo $id; ?>">
                            <input name="<?php echo $id; ?>" type="checkbox" id="<?php echo $id; ?>"
                                   class="mdl-switch__input" <?php
                            echo $checked ? 'checked ' : '';
                            echo $_getvar('disabled'); ?>/>
                            <span class="mdl-switch__label"><?php echo htmlspecialchars($label, ENT_QUOTES); ?></span>
                        </label>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
</div>
