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

$hasActiveFilters = (bool)$_getvar('hasActiveFilters');
?>

<div id="res-content">
    <?php
    if ($data->getData()->getDataCount() === 0): ?>
        <div class="noRes sp-search-empty">
            <p class="sp-search-empty__title"><?php
                echo $hasActiveFilters
                    ? __('No matching accounts found')
                    : __('No records found'); ?></p>
            <p class="sp-search-empty__summary"><?php
                echo __('Showing 0 accounts'); ?></p>
            <?php if ($hasActiveFilters): ?>
                <button type="button" class="sp-empty-reset sp-btn-secondary">
                    <i class="material-icons" aria-hidden="true"><?php echo $icons->clear()->getIcon(); ?></i>
                    <span><?php echo __('Clear filters'); ?></span>
                </button>
            <?php endif; ?>
        </div>
    <?php
    else: ?>
        <!-- Data Header-->
        <div id="search-header">
            <?php
            include $this->includeTemplate('search-header', 'account'); ?>
        </div>

        <?php
        if (AccountSearchItem::$topNavbar): ?>
            <!-- Data Pager -->
            <div id="search-pager-top">
                <?php
                echo $_render('grid', 'pager'); ?>
            </div>
        <?php
        endif; ?>

        <!-- Data Rows-->
        <div id="search-rows">
            <?php
            include $this->includeTemplate('search-rows', 'account'); ?>
        </div>

        <!-- Data Pager -->
        <div id="search-pager-bottom">
            <?php
            echo $_render('grid', 'pager'); ?>
        </div>
    <?php
    endif; ?>
</div>
