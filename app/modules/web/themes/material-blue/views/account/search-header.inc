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
use SP\Modules\Web\Html\DataGrid\DataGridTab;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var ConfigDataInterface $configData
 * @var AccountSearchItem $account
 * @var DataGridTab $data
 */

if (!isset($data)) {
    $data = $_getvar('data');
}

$pager = $data->getPager();
$activeSortKey = $pager->getSortKey();
$activeSortOrder = $pager->getSortOrder();
?>

<div id="data-search-header" class="data-header data-header-minimal">
    <ul role="row">
        <?php
        foreach ($data->getHeader()->getSortFields() as $field):
            $sortKey = $field->getSortKey();
            $isActiveCol = ($activeSortKey == $sortKey);
            $isAsc = $isActiveCol && $activeSortOrder === 0;
            $isDesc = $isActiveCol && $activeSortOrder === 1;
            $ariaSort = $isAsc ? 'ascending' : ($isDesc ? 'descending' : 'none');
            $nextDir = $isAsc ? 1 : 0;
            $sortIcon = $isDesc ? 'arrow_downward' : 'arrow_upward';
            $stateLabel = $isAsc
                ? sprintf('%s (%s)', $field->getTitle(), __('Ascending'))
                : ($isDesc
                    ? sprintf('%s (%s)', $field->getTitle(), __('Descending'))
                    : (string)$field->getTitle());
            ?>
            <li role="columnheader"
                aria-sort="<?php echo $ariaSort; ?>"
                class="<?php echo $isActiveCol ? 'is-sorted' : ''; ?>">
                <button type="button"
                        id="btn-order-<?php echo $sortKey; ?>"
                        class="sp-sort-label<?php echo $isActiveCol ? ' is-sorted filterOn' : ''; ?>"
                        aria-label="<?php echo htmlspecialchars($stateLabel, ENT_QUOTES); ?>"
                        data-start="<?php echo $pager->getLimitStart(); ?>"
                        data-key="<?php echo $sortKey; ?>"
                        data-dir="<?php echo $nextDir; ?>">
                    <span class="sp-sort-label__text"><?php
                        echo htmlspecialchars($field->getName(), ENT_QUOTES); ?></span>
                    <i class="material-icons sp-sort-label__icon" aria-hidden="true"><?php
                        echo $sortIcon; ?></i>
                </button>
                <span for="btn-order-<?php echo $sortKey; ?>"
                      class="mdl-tooltip mdl-tooltip--bottom"><?php
                    echo htmlspecialchars($stateLabel, ENT_QUOTES); ?></span>
            </li>
        <?php
        endforeach; ?>
        <li class="search-filter-spacer" aria-hidden="true"></li>
    </ul>
</div>
