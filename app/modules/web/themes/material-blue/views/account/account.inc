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
use SP\Modules\Web\Mvc\View\Components\SelectItem;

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
$gotData = $_getvar('gotData', false);
$showLinked = $gotData && count($_getvar('linkedAccounts', [])) > 0;
$showFiles = $gotData && $configData->isFilesEnabled() && $accountAcl->isShowFiles();
$showDetails = $gotData && $accountAcl->isShowDetails();
$showPermissions = $accountAcl->isShowPermission()
                   || $_getvar('allowPrivate', false)
                   || $_getvar('allowPrivateGroup', false);
$showCustomFields = count($_getvar('customFields', 0)) > 0;
$isCopy = $_getvar('copyAction', false);
$accountEditName = $_getvar('accountEditName');
$tabPrefix = $isCopy ? 'copy' : ($_getvar('formRoute') === 'account/saveEdit' ? 'edit' : null);
$tabs = [
    'account' => [__('Account'), true],
    'customfield' => [__('Custom Fields'), $showCustomFields],
    'permission' => [__('Permissions'), $showPermissions],
    'file' => [__('Files'), $showFiles],
    'detail' => [__('Details'), $showDetails],
    'linked' => [__('Links'), $showLinked],
];
?>

<div class="data-container sp-account-page<?= $isCopy ? ' sp-account-copy-page' : '' ?>">
    <div id="title" class="titleNormal">
        <i class="material-icons"><?php
            echo $_getvar('title')['icon']; ?></i>
        <?php
        echo $_getvar('title')['name']; ?>
    </div>

    <div class="mdl-tabs <?= $tabPrefix !== null ? 'is-upgraded' : 'mdl-js-tabs mdl-js-ripple-effect' ?>"
         <?php if ($tabPrefix !== null): ?>data-tab-set<?php endif; ?>>
        <div class="mdl-tabs__tab-bar"
             <?php if ($tabPrefix !== null): ?>role="tablist" data-tab-list aria-label="<?= htmlspecialchars(__('Account'), ENT_QUOTES) ?>"<?php endif; ?>>
            <?php foreach ($tabs as $section => [$label, $visible]): ?>
                <?php if (!$visible): continue; endif; ?>
                <?php $active = $section === 'account'; ?>
                <a href="#<?= $section ?>-panel" class="mdl-tabs__tab<?= $active ? ' is-active' : '' ?>"
                   <?php if ($tabPrefix !== null): ?>id="<?= $tabPrefix ?>-<?= $section ?>-tab" role="tab" aria-controls="<?= $section ?>-panel"
                   aria-selected="<?= $active ? 'true' : 'false' ?>" tabindex="<?= $active ? '0' : '-1' ?>"<?php endif; ?>><?= htmlspecialchars($label, ENT_QUOTES) ?></a>
            <?php endforeach; ?>
        </div>

        <form method="post" name="frmaccount" id="frmAccount"
              class="form-action"
              data-onsubmit="account/save"
              data-action-route="<?php
              echo $_getvar('formRoute') ?: ''; ?>"
              data-item-id="<?php
              echo $_getvar('accountId') ?: ''; ?>"
              <?php if ($isCopy): ?>data-copy-source-id="<?= (int)$_getvar('copySourceId') ?>"<?php endif; ?>
              data-hash="">

            <input type="hidden" name="isAjax" value="1">
            <?php if ($accountEditName !== null): ?>
                <input type="hidden" name="original_name" value="<?= htmlspecialchars($accountEditName, ENT_QUOTES) ?>">
            <?php endif; ?>

            <div class="mdl-tabs__panel is-active" id="account-panel"
                 <?php if ($tabPrefix !== null): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-account-tab" tabindex="0"<?php endif; ?>>
                <table class="data">
                    <?php if ($_getvar('passwordSourceName')): ?>
                        <tr class="sp-account-field--wide">
                            <td class="descField"><?php echo __('Password source'); ?></td>
                            <td class="valField" id="password-source-account"><?php echo htmlspecialchars($_getvar('passwordSourceName'), ENT_QUOTES); ?></td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="descField"><?php
                            echo __('Name'); ?></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="name" name="name" type="text"
                                       required
                                       aria-describedby="account-name-error"
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       maxlength="100"
                                       value="<?php
                                       echo $gotData
                                           ? htmlspecialchars($accountEditName ?? $accountView->getName(), ENT_QUOTES)
                                           : ''; ?>"
                                    <?php
                                    echo $_getvar('readonly'); ?>
                                >
                                <label class="mdl-textfield__label"
                                       for="name"><?php
                                    echo __('Account name'); ?></label>
                                <span class="mdl-textfield__error" id="account-name-error"><?php
                                    echo __('Required'); ?></span>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td class="descField"><label for="client_id"><?php
                            echo __('Client'); ?></label></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('Client'); ?></div>

                            <select id="client_id" name="client_id"
                                    class="select-box"
                                    required <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Client'); ?></option>
                                <?php
                                /** @var SelectItem $client */
                                foreach ($_getvar('clients') as $client): ?>
                                    <option
                                            value="<?php
                                            echo $client->getId(); ?>"
                                        <?php
                                        echo ($gotData && $client->getId() === $accountView->getClientId())
                                            ? 'selected'
                                            : ''; ?>
                                    >
                                        <?php
                                        echo htmlspecialchars($client->getName(), ENT_QUOTES); ?>
                                    </option>
                                <?php
                                endforeach; ?>
                            </select>
                            <?php
                            if ($_getvar('addClientEnabled')): ?>
                                <button type="button" class="btn-action btn-add-select sp-account-add"
                                   title="<?php
                                   echo __('New Client'); ?>"
                                   aria-label="<?php echo __('New Client'); ?>"
                                   data-action-route="<?php
                                   echo $_getvar('addClientRoute'); ?>"
                                   data-item-route="items/clients"
                                   data-item-dst="client_id"
                                   data-item-id="0"
                                   data-onclick="appMgmt/show"><i class="material-icons" aria-hidden="true"><?php
                                    echo $icons->add()->getIcon(); ?></i></button>
                            <?php
                            endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="descField"><label for="category_id"><?php
                            echo __('Category'); ?></label></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('Category'); ?></div>

                            <select id="category_id" name="category_id"
                                    class="select-box"
                                    required <?php
                            echo $_getvar('disabled'); ?>>
                                <option value=""><?php
                                    echo __('Select Category'); ?></option>
                                <?php
                                /** @var SelectItem $category */
                                foreach ($_getvar('categories') as $category): ?>
                                    <option
                                            value="<?php
                                            echo $category->getId(); ?>"
                                        <?php
                                        echo ($gotData && $category->getId() === $accountView->getCategoryId())
                                            ? 'selected'
                                            : ''; ?>
                                    >
                                        <?php
                                        echo htmlspecialchars($category->getName(), ENT_QUOTES); ?>
                                    </option>
                                <?php
                                endforeach; ?>
                            </select>
                            <?php
                            if ($_getvar('addCategoryEnabled')): ?>
                                <button type="button" class="btn-action btn-add-select sp-account-add"
                                   title="<?php
                                   echo __('New Category'); ?>"
                                   aria-label="<?php echo __('New Category'); ?>"
                                   data-action-route="<?php
                                   echo $_getvar('addCategoryRoute'); ?>"
                                   data-item-route="items/categories"
                                   data-item-dst="category_id"
                                   data-item-id="0"
                                   data-onclick="appMgmt/show"><i class="material-icons" aria-hidden="true"><?php
                                    echo $icons->add()->getIcon(); ?></i></button>
                            <?php
                            endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="descField"><?php
                            echo __('URL / IP'); ?></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="url" name="url" type="text"
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       maxlength="255"
                                       value="<?php
                                       echo $gotData
                                           ? htmlspecialchars($accountView->getUrl(), ENT_QUOTES)
                                           : ''; ?>"
                                    <?php
                                    echo $_getvar('readonly'); ?>
                                >
                                <label class="mdl-textfield__label"
                                       for="url"><?php
                                    echo __('Access URL or IP'); ?></label>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td class="descField"><?php
                            echo __('User'); ?></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                <input id="login" name="login" type="text"
                                       class="mdl-textfield__input mdl-color-text--indigo-400"
                                       maxlength="50"
                                       value="<?php
                                       echo $gotData
                                           ? htmlspecialchars($accountView->getLogin(), ENT_QUOTES)
                                           : ''; ?>"
                                    <?php
                                    echo $_getvar('readonly'); ?>
                                >
                                <label class="mdl-textfield__label"
                                       for="login"><?php
                                    echo __('Access user'); ?></label>
                            </div>
                        </td>
                    </tr>
                    <?php
                    if ($accountAcl->isShowPass()): ?>
                        <tr>
                            <td class="descField"><?php
                                echo __('Password'); ?></td>
                            <td class="valField sp-account-password">
                                <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                    <input id="password" name="password"
                                           type="password" required
                                           class="mdl-textfield__input mdl-color-text--indigo-400 passwordfield__input"
                                           maxlength="255"
                                           autocomplete="off">
                                    <label class="mdl-textfield__label"
                                           for="password"><?php
                                        echo __('Password'); ?></label>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td class="descField"><?php
                                echo __('Password (repeat)'); ?></td>
                            <td class="valField">
                                <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                    <input id="password_repeat"
                                           name="password_repeat"
                                           type="password" required
                                           class="mdl-textfield__input mdl-color-text--indigo-400"
                                           maxlength="255" autocomplete="off">
                                    <label class="mdl-textfield__label"
                                           for="password_repeat"><?php
                                        echo __('Password (repeat)'); ?></label>
                                </div>
                            </td>
                        </tr>
                        <?php
                        if ($configData->isAccountExpireEnabled()): ?>
                            <tr>
                                <td class="descField"><?php
                                    echo __('Password Expiry Date'); ?></td>
                                <td class="valField">
                                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                                        <input id="password_date_expire"
                                               name="password_date_expire"
                                               type="date"
                                               class="mdl-textfield__input mdl-color-text--indigo-400 password-datefield__input"
                                               value="<?php
                                               echo $_getvar('accountPassDateChange'); ?>"
                                               data-dst-unix="password_date_expire_unix"
                                            <?php
                                            echo $_getvar('readonly'); ?>
                                        >
                                        <input type='hidden'
                                               name='password_date_expire_unix'
                                               value=""/>
                                        <label class="mdl-textfield__label"
                                               for="password_date_expire"><?php
                                            echo __('Date'); ?></label>
                                    </div>

                                    <i class="material-icons btn-action"
                                       title="<?php
                                       echo __('Select date'); ?>">date_range</i>
                                </td>
                            </tr>
                        <?php
                        endif; ?>
                    <?php
                    endif; ?>
                    <tr class="sp-account-field--wide">
                        <td class="descField"><?php
                            echo __('Notes'); ?></td>
                        <td class="valField">
                            <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <textarea
                                class="mdl-textfield__input mdl-color-text--indigo-400"
                                rows="3" id="notes"
                                name="notes"
                                maxlength="5000" <?php
                        echo $_getvar('readonly'); ?>><?php
                            echo $gotData
                                ? htmlspecialchars($accountView->getNotes(), ENT_QUOTES) : ''; ?></textarea>
                                <label class="mdl-textfield__label"
                                       for="notes"><?php
                                    echo __('Notes about the account'); ?></label>
                            </div>
                        </td>
                    </tr>
                    <tr class="sp-account-field--wide">
                        <td class="descField"><?php
                            if (!$_getvar('isView')): ?><label for="tags"><?php
                            echo __('Tags'); ?></label><?php
                            else: echo __('Tags'); endif; ?></td>
                        <td class="valField">
                            <div class="lowres-title"><?php
                                echo __('Tags'); ?></div>

                            <?php
                            if (!$_getvar('isView')): ?>
                                <select id="tags" name="tags[]"
                                        multiple="multiple"
                                        class="select-box-tags">
                                    <option value=""><?php
                                        echo __('Select Tags'); ?></option>
                                    <?php
                                    /** @var SelectItem $tag */
                                    foreach ($_getvar('tags') as $tag): ?>
                                        <option value="<?php
                                        echo $tag->getId(); ?>"
                                            <?php
                                            echo $tag->isSelected() ? 'selected' : ''; ?>>
                                            <?php
                                            echo htmlspecialchars($tag->getName(), ENT_QUOTES); ?>
                                        </option>
                                    <?php
                                    endforeach; ?>
                                </select>
                                <?php
                                if ($_getvar('addTagEnabled')): ?>
                                    <button type="button" class="btn-action btn-add-select sp-account-add"
                                       title="<?php
                                       echo __('New Tag'); ?>"
                                       aria-label="<?php echo __('New Tag'); ?>"
                                       data-action-route="<?php
                                       echo $_getvar('addTagRoute'); ?>"
                                       data-item-route="items/tags"
                                       data-item-dst="tags"
                                       data-item-id="0"
                                       data-onclick="appMgmt/show"><i class="material-icons" aria-hidden="true">
                                        <?php
                                        echo $icons->add()->getIcon(); ?>
                                    </i></button>
                                <?php
                                endif; ?>
                                <?php
                                if ($_getvar('copyAction')): ?>
                                    <input type="hidden" name="tags_update"
                                           value="1">
                                <?php
                                endif; ?>
                            <?php
                            else: ?>
                                <div class="tag-list-box">
                                    <div class="tag-list-body">
                                        <div class="tags-list-items">
                                            <?php
                                            /** @var SelectItem $tag */
                                            foreach ($_getvar('tags') as $tag): ?>
                                                <?php
                                                if ($tag->isSelected()): ?>
                                                    <span class="tag"><?php
                                                        echo htmlspecialchars($tag->getName(), ENT_QUOTES); ?></span>
                                                <?php
                                                endif; ?>
                                            <?php
                                            endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php
                            endif; ?>
                        </td>
                    </tr>

                    <?php
                    if (!$showLinked): ?>
                        <tr>
                            <td class="descField"><label for="parent_account_id"><?php
                                echo __('Linked Account'); ?></label></td>
                            <td class="valField">
                                <div class="lowres-title"><?php
                                    echo __('Linked Account'); ?></div>

                                <select id="parent_account_id"
                                        name="parent_account_id"
                                        class="select-box select-box-deselect" <?php
                                echo $_getvar('disabled'); ?>
                                        data-sk="<?php
                                        echo $_getvar('sk'); ?>"
                                        data-action-route="items/accountsUser"
                                        data-item-id="<?php
                                        echo $gotData ? (int)$_getvar('accountId') : 0; ?>"
                                        data-selected-id="<?php
                                        echo $gotData ? $accountView->getParentId() : ''; ?>">
                                    <option value=""><?php
                                        echo __('Select Account'); ?></option>
                                </select>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <?php
                    if ($accountAcl->isShowHistory()
                        && count($_getvar('historyData', [])) > 0
                    ): ?>
                        <tr>
                            <td class="descField"><label for="history_id"><?php
                                echo __('History'); ?></label></td>
                            <td class="valField">
                                <div class="lowres-title"><?php
                                    echo __('History'); ?></div>

                                <select id="history_id" name="history_id"
                                        class="select-box"
                                        data-action-route="account/viewHistory"
                                        data-onchange="account/viewHistory">
                                    <option value=""><?php
                                        echo __('Select date'); ?></option>
                                    <?php
                                    /** @var SelectItem $history */
                                    foreach ($_getvar('historyData') as $history): ?>
                                        <option
                                                value="<?php
                                                echo $history->getId(); ?>">
                                            <?php
                                            echo htmlspecialchars($history->getName(), ENT_QUOTES); ?>
                                        </option>
                                    <?php
                                    endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <?php
                    if ($_getvar('editAction')
                        && $_getvar('isModified', false)
                        && $accountView->getUserEditName()
                    ): ?>
                        <tr>
                            <td class="descField"><?php
                                echo __('Last Modification'); ?></td>
                            <td class="valField"><?php
                                printf(
                                    '%s (%s)',
                                    $accountView->getDateEdit(),
                                    htmlspecialchars($accountView->getUserEditName(), ENT_QUOTES)
                                ); ?>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <?php
                    if ($_getvar('publicLinkShow', false) === true
                        && $_getvar('publicLinkUrl') !== null
                    ): ?>
                        <tr>
                            <td class="descField"><?php
                                echo __('Public Link'); ?></td>
                            <td class="valField">
                                <div class="lowres-title"><?php
                                    echo __('Public Link'); ?></div>

                                <a href="<?php
                                echo $_getvar('publicLinkUrl'); ?>"
                                   target="_blank"
                                   title="<?php
                                   echo __('Public Link'); ?>">
                                    <i class="material-icons"><?php
                                        echo $icons->publicLink()->getIcon(); ?></i>
                                </a>
                            </td>
                        </tr>
                    <?php
                    endif; ?>

                    <?php
                    if ($_getvar('accountId')): ?>
                        <tr>
                            <td class="descField"><?php
                                echo __('Direct Link'); ?></td>
                            <td class="valField">
                                <div class="lowres-title"><?php
                                    echo __('Direct Link'); ?></div>

                                <a href="<?php
                                echo $_getvar('deepLink'); ?>"
                                   target="_blank"
                                   title="<?php
                                   echo __('Direct Link'); ?>">
                                    <i class="material-icons"><?php
                                        echo $icons->publicLink()->getIcon(); ?></i>
                                </a>
                            </td>
                        </tr>
                    <?php
                    endif; ?>
                </table>
            </div>

            <div class="mdl-tabs__panel" id="customfield-panel"
                 <?php if ($tabPrefix !== null && $showCustomFields): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-customfield-tab" tabindex="0" hidden<?php endif; ?>>
                <?php
                if ($showCustomFields): ?>
                    <div id="data-customfields">
                        <table class="data">
                            <?php
                            include $this->includeTemplate('aux-customfields', 'common'); ?>
                        </table>
                    </div>
                <?php
                endif; ?>
            </div>

            <div class="mdl-tabs__panel" id="permission-panel"
                 <?php if ($tabPrefix !== null && $showPermissions): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-permission-tab" tabindex="0" hidden<?php endif; ?>>
                <?php
                if ($showPermissions):
                    include $this->includeTemplate('account-permissions');
                endif; ?>
            </div>
        </form>

        <div class="mdl-tabs__panel" id="file-panel"
             <?php if ($tabPrefix !== null && $showFiles): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-file-tab" tabindex="0" hidden<?php endif; ?>>
            <?php
            if ($showFiles) :
                include $this->includeTemplate('files');
            endif; ?>
        </div>

        <div class="mdl-tabs__panel" id="detail-panel"
             <?php if ($tabPrefix !== null && $showDetails): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-detail-tab" tabindex="0" hidden<?php endif; ?>>
            <?php
            if ($showDetails):
                include $this->includeTemplate('details');
            endif; ?>
        </div>

        <div class="mdl-tabs__panel" id="linked-panel"
             <?php if ($tabPrefix !== null && $showLinked): ?>role="tabpanel" aria-labelledby="<?= $tabPrefix ?>-linked-tab" tabindex="0" hidden<?php endif; ?>>
            <?php
            if ($showLinked):
                include $this->includeTemplate('linkedAccounts');
            endif; ?>
        </div>
    </div>

    <?php
    include $this->includeTemplate('actions'); ?>
</div>
