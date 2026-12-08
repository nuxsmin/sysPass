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
 * @var UserPreferences $userPreferences
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\User\Models\UserPreferences;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use SP\Modules\Web\Html\ContextualHelp;

use function SP\__;

$userPreferences = $_getvar('userPreferences');
?>

<div id="title" class="titleNormal">
    <i class="material-icons">home</i>
    <?php
    echo __('Site'); ?>
</div>

<form method="post" name="frmPreferences" id="frmPreferences"
      class="form-action"
      data-onsubmit="user/saveSettings"
      data-action-route="<?php
      echo $_getvar('route'); ?>"
      data-appearance-save="themeMode"
      data-reload="1"
      data-hash="">

    <table id="tblSite" class="data tblConfig">
        <tr>
            <td class="descField"><label for="sel-userlang"><?php
                echo __('Language'); ?></label></td>
            <td class="valField">
                <div class="lowres-title"><?php
                    echo __('Language'); ?></div>

                <select name="userlang" id="sel-userlang" size="1"
                        class="select-box sel-chosen-ns">
                    <?php
                    /** @var SelectItem $lang */
                    foreach ($_getvar('langs') as $langName => $lang): ?>
                        <option
                                value='<?php
                                echo $lang->getId(); ?>' <?php
                        echo $lang->isSelected() ? 'selected' : ""; ?>><?php
                            echo $lang->getName(); ?></option>
                    <?php
                    endforeach; ?>
                </select>
            </td>
        </tr>
        <tr>
            <td class="descField"><label for="sel-usertheme"><?php
                echo __('Visual Theme'); ?></label></td>
            <td class="valField">
                <div class="lowres-title"><?php
                    echo __('Visual Theme'); ?></div>

                <select name="usertheme" id="sel-usertheme" size="1"
                        class="select-box sel-chosen-ns">
                    <?php
                    /** @var SelectItem $theme */
                    foreach ($_getvar('themes') as $theme): ?>
                        <option
                                value='<?php
                                echo $theme->getId(); ?>' <?php
                        echo $theme->isSelected() ? 'selected' : ""; ?>><?php
                            echo $theme->getName(); ?></option>
                    <?php
                    endforeach; ?>
                </select>
            </td>
        </tr>
        <tr>
            <td class="descField"><label for="settings-theme-mode"><?= __('Appearance') ?></label></td>
            <td class="valField">
                <div class="lowres-title"><?= __('Appearance') ?></div>
                <select name="themeMode" id="settings-theme-mode" size="1"
                        class="select-box sel-chosen-ns sp-selectize-accessible" data-allow-empty-option="true">
                    <?php include $this->includePartial('appearance-options'); ?>
                </select>
            </td>
        </tr>
        <tr>
            <td class="descField">
                <label for="resultsperpage"><?php
                    echo __('Results per page'); ?></label>
                <?= ContextualHelp::render(
                    'preferences-results-help',
                    __('Results per page'),
                    __('Number of results per page to display when performing a search.')
                ) ?>
            </td>
            <td class="valField">
                <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                    <input id="resultsperpage" name="resultsperpage" aria-describedby="preferences-results-help"
                           type="number" step="6"
                           pattern="[0-9]{1,5}"
                           class="mdl-textfield__input mdl-color-text--indigo-400"
                           maxlength="5"
                           value="<?php
                           echo $userPreferences->getResultsPerPage(); ?>"
                           required/>
                    <label class="mdl-textfield__label"
                           for="resultsperpage"><?php
                        echo __('Results per page'); ?></label>
                </div>
            </td>
        </tr>
        <tr>
            <td class="descField"></td>
            <td class="valField">
                <ul class="usersettings-general-list-action mdl-list">
                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="account_link">
                                <input type="checkbox" id="account_link"
                                       class="mdl-switch__input"
                                       name="account_link" <?php
                                echo $userPreferences->isAccountLink() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Account name as link'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Enables to use the account name as a link to account details.'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="sort_views">
                                <input type="checkbox" id="sort_views"
                                       class="mdl-switch__input"
                                       name="sort_views" <?php
                                echo $userPreferences->isSortViews() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Sort search results by views'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Sorts accounts search results by the number of account\'s views'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="top_navbar">
                                <input type="checkbox" id="top_navbar"
                                       class="mdl-switch__input"
                                       name="top_navbar" <?php
                                echo $userPreferences->isTopNavbar() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Navigation bar on top'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Displays a navigation bar on top of the search results.'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="optional_actions">
                                <input type="checkbox" id="optional_actions"
                                       class="mdl-switch__input"
                                       name="optional_actions" <?php
                                echo $userPreferences->isOptionalActions() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Show Hidden Actions'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Always display hidden actions on the accounts search page.'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="resultsascards">
                                <input type="checkbox" id="resultsascards"
                                       class="mdl-switch__input"
                                       name="resultsascards" <?php
                                echo $userPreferences->isResultsAsCards() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Results like Cards'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Displays account\'s search results on a card like format.'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="check_notifications">
                                <input type="checkbox" id="check_notifications"
                                       class="mdl-switch__input"
                                       name="check_notifications" <?php
                                echo $userPreferences->isCheckNotifications() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('In-App Notifications'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Enables the active In-App notifications polling'); ?>
                            </span>
                        </span>
                    </li>

                    <li class="mdl-list__item mdl-list__item--two-line">
                        <div class="mdl-switch__box">
                            <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect"
                                   for="show_account_search_filters">
                                <input type="checkbox"
                                       id="show_account_search_filters"
                                       class="mdl-switch__input"
                                       name="show_account_search_filters" <?php
                                echo $userPreferences->isShowAccountSearchFilters() ? 'checked' : ''; ?>/>
                            </label>
                        </div>

                        <span class="mdl-list__item-primary-content">
                            <span><?php
                                echo __('Show Filters'); ?></span>
                            <span class="mdl-list__item-sub-title">
                                <?php
                                echo __('Displays the additional filters selection on the accounts search.'); ?>
                            </span>
                        </span>
                    </li>
                </ul>
            </td>
        </tr>
    </table>

    <input type="hidden" name="isAjax" value="1"/>
</form>
<div class="tab-actions">
    <ul>
        <li>
            <button id="btnBack" type="button"
                    class="btn-back mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                    echo $icons->back()->getClassButton(); ?>"
                    title="<?php
                    echo __('Back'); ?>">
                <i class="material-icons"><?php
                    echo $icons->back()->getIcon(); ?></i>
            </button>
        </li>
        <li>
            <button form="frmPreferences"
                    class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                    echo $icons->save()->getClassButton(); ?>"
                    title="<?php
                    echo $icons->save()->getTitle(); ?>">
                <i class="material-icons"><?php
                    echo $icons->save()->getIcon(); ?></i>
            </button>
        </li>
    </ul>
    <div role="status" data-appearance-save-status="frmPreferences"
         data-pending-message="<?= htmlspecialchars(__('Saving settings…'), ENT_QUOTES, 'UTF-8') ?>"></div>
</div>
