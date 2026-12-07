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

use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\DataGrid\DataGrid;
use SP\Modules\Web\Mvc\View\Components\SelectItem;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var ConfigDataInterface $configData
 * @var AccountSearchItem $account
 * @var DataGrid $data
 */

if (!isset($data)) {
    $data = $_getvar('data');
}

$searchFavorites = $_getvar('searchFavorites');
$searchTags = array_values(array_filter(array_map('strval', (array)$_getvar('searchTags'))));
$hasSelectedTags = count($searchTags) > 0;
$pager = $data->getPager();
$canCreateAccount = (bool)$_getvar('canCreateAccount');
$createAccountRoute = (string)$_getvar('createAccountRoute');
?>
<div id="searchbox" class="sp-searchbox">
    <form method="post" name="frmSearch" id="frmSearch" class="form-action"
          data-onsubmit="account/search"
          data-action-route="<?php
          echo $_getvar('searchRoute'); ?>">
        <div class="sp-searchbox__primary">
            <div class="search-text">
                <i class="material-icons sp-searchbox__icon" aria-hidden="true">search</i>
                <label class="sp-sr-only" for="search"><?php
                    echo __('Search accounts, users, URLs…'); ?></label>
                <input class="sp-searchbox__input"
                       type="text"
                       id="search"
                       name="search"
                       placeholder="<?php
                       echo htmlspecialchars(__('Search accounts, users, URLs…'), ENT_QUOTES); ?>"
                       value="<?php
                       echo htmlspecialchars((string)$_getvar('searchTxt'), ENT_QUOTES); ?>"/>

                <?php
                $searchHelpId = 'account-search-help';
                include $this->includePartial('help_account_search'); ?>
            </div>

            <div class="search-filters search-filters--selects">
                <select id="client" name="client"
                        aria-label="<?php echo htmlspecialchars(__('Client'), ENT_QUOTES); ?>"
                        class="select-box select-box-deselect">
                    <option value=""><?php
                        echo __('All clients'); ?></option>
                    <?php
                    /** @var SelectItem $client */
                    foreach ($_getvar('clients') as $client): ?>
                        <option
                                value="<?php
                                echo $client->getId(); ?>" <?php
                        echo $client->isSelected() ? 'selected' : ''; ?>><?php
                            echo htmlspecialchars($client->getName(), ENT_QUOTES); ?></option>
                    <?php
                    endforeach; ?>
                </select>

                <select id="category" name="category"
                        aria-label="<?php echo htmlspecialchars(__('Category'), ENT_QUOTES); ?>"
                        class="select-box select-box-deselect">
                    <option value=""><?php
                        echo __('All categories'); ?></option>
                    <?php
                    /** @var SelectItem $category */
                    foreach ($_getvar('categories') as $category): ?>
                        <option
                                value="<?php
                                echo $category->getId(); ?>" <?php
                        echo $category->isSelected() ? 'selected' : ''; ?>><?php
                            echo htmlspecialchars($category->getName(), ENT_QUOTES); ?></option>
                    <?php
                    endforeach; ?>
                </select>
            </div>

            <?php if ($canCreateAccount && $createAccountRoute !== ''): ?>
                <div class="sp-searchbox__actions">
                    <button type="button"
                            id="btn-search-create"
                            class="sp-search-create sp-btn-primary"
                            data-route="<?php echo htmlspecialchars($createAccountRoute, ENT_QUOTES); ?>"
                            data-view="account">
                        <i class="material-icons" aria-hidden="true">add</i>
                        <span><?php echo __('New Account'); ?></span>
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <div class="sp-searchbox__secondary">
            <div class="sp-searchbox__filter-group">
                <?php
                if ($_getvar('showGlobalSearch')
                    && !$_getvar('isAdmin')
                ):
                    ?>
                    <label class="mdl-switch mdl-js-switch mdl-js-ripple-effect mdl-switch--inline sp-searchbox__switch"
                           for="globalSearch"
                           title="<?php
                           echo htmlspecialchars(__('Global search'), ENT_QUOTES); ?>">
                        <input type="checkbox" id="globalSearch"
                               class="mdl-switch__input"
                               aria-label="<?php echo htmlspecialchars(__('Global search'), ENT_QUOTES); ?>"
                               name="chkgsearch"
                            <?php
                            echo $_getvar('searchGlobal') ? 'checked="checked"' : ''; ?>/>
                        <span class="mdl-switch__label"><?php
                            echo __('Global'); ?></span>
                    </label>
                    <input type="hidden" name="gsearch"
                           value="<?php
                           echo $_getvar('searchGlobal'); ?>">
                <?php
                endif; ?>

                <button type="button" id="btn-favorite"
                        class="icon-searchfav sp-filter-toggle<?php echo $searchFavorites === true ? ' is-active' : ''; ?>"
                        aria-pressed="<?php echo $searchFavorites === true ? 'true' : 'false'; ?>">
                    <i class="material-icons"
                       aria-hidden="true"><?php echo $searchFavorites === true ? 'star' : 'star_border'; ?></i>
                    <span><?php echo __('Favorites'); ?></span>
                </button>
                <span for="btn-favorite"
                      class="mdl-tooltip mdl-tooltip--bottom"><?php
                    echo htmlspecialchars(
                        $searchFavorites === true ? __('Display All') : __('Show Favorites'),
                        ENT_QUOTES
                    ); ?></span>

                <button type="button" id="btn-filters"
                        class="show-filter sp-filter-toggle<?php echo $hasSelectedTags ? ' is-active' : ''; ?>"
                        aria-expanded="false"
                        aria-controls="search-filters-tags"
                        data-state="0"
                        data-show="<?php
                        echo AccountSearchItem::$showTags; ?>"
                        data-icon-down="expand_more"
                        data-icon-up="expand_less">
                    <i class="material-icons" aria-hidden="true">local_offer</i>
                    <span><?php echo __('Tags'); ?></span>
                    <i class="material-icons sp-filter-toggle__chevron" aria-hidden="true">expand_more</i>
                </button>
                <span for="btn-filters"
                      class="mdl-tooltip mdl-tooltip--bottom"><?php
                    echo __('More Filters'); ?></span>

                <div id="search-selected-tags"
                     class="sp-searchbox__selected-tags"
                     aria-label="<?php echo htmlspecialchars(__('Selected tags'), ENT_QUOTES); ?>"
                     data-remove-label="<?php echo htmlspecialchars(__('Remove tag %s'), ENT_QUOTES); ?>">
                    <?php
                    /** @var SelectItem $tag */
                    foreach ($_getvar('tags') as $tag):
                        if (!$tag->isSelected()) {
                            continue;
                        }
                        ?>
                        <button type="button"
                                class="sp-selected-tag"
                                data-tag-id="<?php echo $tag->getId(); ?>"
                                aria-label="<?php echo htmlspecialchars(sprintf(__('Remove tag %s'), $tag->getName()), ENT_QUOTES); ?>">
                            <span class="sp-selected-tag__label"><?php echo htmlspecialchars($tag->getName(), ENT_QUOTES); ?></span>
                            <i class="material-icons sp-selected-tag__remove" aria-hidden="true">close</i>
                        </button>
                    <?php
                    endforeach; ?>
                </div>

                <button type="reset" id="btn-reset"
                        class="btn-clear sp-filter-clear"
                        aria-label="<?php echo htmlspecialchars(__('Clear filters'), ENT_QUOTES); ?>">
                    <i class="material-icons" aria-hidden="true"><?php
                        echo $icons->clear()->getIcon(); ?></i>
                    <span><?php echo __('Clear filters'); ?></span>
                </button>
                <span for="btn-reset"
                      class="mdl-tooltip mdl-tooltip--bottom"><?php
                    echo htmlspecialchars(__('Clear filters'), ENT_QUOTES); ?></span>
            </div>

            <div class="sp-searchbox__display-group">
                <div class="filter-buttons filter-slider">
                    <label for="rpp" class="sp-density-label"><?php
                        echo __('Per page'); ?></label>
                    <input id="rpp" name="rpp" class="mdl-slider mdl-js-slider"
                           type="range"
                           min="3" step="3"
                           aria-label="<?php echo htmlspecialchars(__('Accounts per page'), ENT_QUOTES); ?>"
                           value="<?php
                           echo $pager->getLimitCount(); ?>"/>
                    <span id="txt-slider" class="sp-tabular sp-density-value"><?php
                        echo (int)$pager->getLimitCount(); ?></span>
                    <span for="rpp"
                          class="mdl-tooltip mdl-tooltip--bottom"><?php
                        echo __('Accounts per page'); ?></span>
                </div>
            </div>
        </div>

        <div id="search-filters-tags" class="search-filters-tags">
            <select id="tags" name="tags[]"
                    aria-label="<?php echo htmlspecialchars(__('Tags'), ENT_QUOTES); ?>"
                    class="select-box" multiple>
                <option value=""><?php
                    echo __('All tags'); ?></option>
                <?php
                /** @var SelectItem $tag */
                foreach ($_getvar('tags') as $tag): ?>
                    <option
                            value="<?php
                            echo $tag->getId(); ?>" <?php
                    echo $tag->isSelected() ? 'selected' : ''; ?>><?php
                        echo htmlspecialchars($tag->getName(), ENT_QUOTES); ?></option>
                <?php
                endforeach; ?>
            </select>
        </div>

        <input type="submit" style="visibility: hidden" tabindex="-1" aria-hidden="true"/>

        <input type="hidden" name="start"
               value="<?php
               echo $pager->getLimitStart(); ?>">
        <input type="hidden" name="skey"
               value="<?php
               echo $pager->getSortKey(); ?>"/>
        <input type="hidden" name="sorder"
               value="<?php
               echo $pager->getSortOrder(); ?>"/>
        <input type="hidden" name="searchfav"
               value="<?php
               echo $searchFavorites === true ? 1 : 0; ?>"/>
        <input type="hidden" name="isAjax" value="1">
    </form>
    <p id="search-results-status" class="sp-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
</div>
