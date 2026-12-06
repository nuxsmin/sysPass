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
            $classDown = $isAsc ? 'sp-color--accent is-active' : 'md-dark md-inactive';
            $classUp = $isDesc ? 'sp-color--accent is-active' : 'md-dark md-inactive';
            ?>
            <li role="columnheader"
                aria-sort="<?php echo $ariaSort; ?>"
                class="<?php echo $isActiveCol ? 'is-sorted' : ''; ?>">
                <button type="button"
                        id="btn-order-<?php echo $sortKey; ?>"
                        class="sp-sort-label<?php echo $isActiveCol ? ' filterOn' : ''; ?>"
                        aria-label="<?php echo htmlspecialchars($field->getTitle(), ENT_QUOTES); ?>"
                        data-start="<?php echo $pager->getLimitStart(); ?>"
                        data-key="<?php echo $sortKey; ?>"
                        data-dir="<?php echo $nextDir; ?>">
                    <?php echo htmlspecialchars($field->getName(), ENT_QUOTES); ?>
                </button>
                <span for="btn-order-<?php echo $sortKey; ?>"
                      class="mdl-tooltip mdl-tooltip--bottom"><?php
                    echo htmlspecialchars((string)$field->getTitle(), ENT_QUOTES); ?></span>
                <span class="sp-sort-arrows">
                    <button type="button"
                            class="icon material-icons sort-down cursor-pointer <?php
                            echo $classDown; ?>"
                            aria-label="<?php echo htmlspecialchars($field->getTitle() . ' - ' . __('Ascending'), ENT_QUOTES); ?>"
                            aria-pressed="<?php echo $isAsc ? 'true' : 'false'; ?>"
                            data-start="<?php echo $pager->getLimitStart(); ?>"
                            data-key="<?php echo $sortKey; ?>"
                            data-dir="0">
                        <?php echo $field->getIconDown()->getIcon(); ?>
                    </button>
                    <button type="button"
                            class="icon material-icons sort-up cursor-pointer <?php
                            echo $classUp; ?>"
                            aria-label="<?php echo htmlspecialchars($field->getTitle() . ' - ' . __('Descending'), ENT_QUOTES); ?>"
                            aria-pressed="<?php echo $isDesc ? 'true' : 'false'; ?>"
                            data-start="<?php echo $pager->getLimitStart(); ?>"
                            data-key="<?php echo $sortKey; ?>"
                            data-dir="1">
                        <?php echo $field->getIconUp()->getIcon(); ?>
                    </button>
                </span>
            </li>
        <?php
        endforeach; ?>
        <li class="search-filter-spacer" aria-hidden="true"></li>
    </ul>
</div>
