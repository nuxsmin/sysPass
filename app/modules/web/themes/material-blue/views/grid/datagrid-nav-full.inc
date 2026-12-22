<?php
/**
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * @var SP\Modules\Web\Html\DataGrid\DataGridInterface $data
 * @var TemplateInterface $this
 * @var callable $_getvar
 */

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

if (!isset($data)) {
    $data = $_getvar('data');
}

$pager = $data->getPager();
$isAccountSearch = $data->getId() === 'gridSearch';
$totalRows = (int)$data->getData()->getDataCount();
$showPagination = $isAccountSearch || $totalRows > 0;
$limitCount = (int)$pager->getLimitCount();
$limitStart = (int)$pager->getLimitStart();
$rangeStart = $totalRows > 0 ? ($limitStart + 1) : 0;
$rangeEnd = $totalRows > 0
    ? ($limitCount > 0 ? min($limitStart + $limitCount, $totalRows) : $totalRows)
    : 0;
if ($isAccountSearch) {
    $summaryText = $totalRows === 0
        ? __('Showing 0 accounts')
        : sprintf(
            ngettext(
                'Showing %1$d–%2$d of %3$d account',
                'Showing %1$d–%2$d of %3$d accounts',
                $totalRows
            ),
            $rangeStart,
            $rangeEnd,
            $totalRows
        );
    $firstPage = max(1, $pager->getFirstPage());
    $lastPage = $totalRows > 0 ? max($firstPage, $pager->getLastPage()) : 1;
    $pageText = sprintf(__('Page %1$d of %2$d'), $firstPage, $lastPage);
} else {
    $summaryText = $totalRows > 0
        ? sprintf('%s: %d–%d / %d', __('Results'), $rangeStart, $rangeEnd, $totalRows)
        : sprintf('%s: 0', __('Results'));
    $pageText = sprintf(
        '%s %d / %d (%d)',
        __('Page'),
        $pager->getFirstPage(),
        $pager->getLastPage(),
        $limitCount
    );
}
?>
<div class="pager sp-pager"<?= match ($data->getId()) {
    'tblAccountsHistory' => ' data-history-start="' . $limitStart . '"',
    'tblCustomFields' => ' data-field-start="' . $limitStart . '"',
    default => '',
} ?>>
    <div class="pager-left">
        <span class="sp-pager__summary sp-tabular">
            <?php echo htmlspecialchars($summaryText, ENT_QUOTES); ?>
        </span>
        <?php if (defined('DEBUG') && DEBUG): ?>
            <span class="sp-pager__timing sp-tabular"><?php echo htmlspecialchars((string)$data->getTime(), ENT_QUOTES); ?>s</span>
        <?php endif; ?>
        <?php if ($pager->getFilterOn()): ?>
            <?php if ($isAccountSearch): ?>
                <span class="sp-pager__indicator"><?php echo htmlspecialchars(__('Sorted by views'), ENT_QUOTES); ?></span>
            <?php else: ?>
                <span class="filter-on sp-pager__filter"><?php echo __('Filter ON'); ?></span>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <div class="pager-right">
        <?php if ($showPagination && $pager->getLimitStart() > 0): ?>
            <button type="button"
                    id="btn-pager-first"
                    class="btn-action-pager sp-pager-btn <?php echo $pager->getIconFirst()->getClass(); ?>"
                    aria-label="<?php echo htmlspecialchars($pager->getIconFirst()->getTitle(), ENT_QUOTES); ?>"
                    title="<?php echo htmlspecialchars($pager->getIconFirst()->getTitle(), ENT_QUOTES); ?>"
                    data-action-id="<?php echo $pager->getSourceAction()->getId(); ?>"
                    data-action-form="<?php echo $pager->getSourceAction()->getName(); ?>"
                    data-start="<?php echo $pager->getFirst(); ?>"
                    data-count="<?php echo $pager->getLimitCount(); ?>"
                    data-onclick="<?php echo $pager->getOnClick(); ?>">
                <i class="material-icons" aria-hidden="true"><?php echo $pager->getIconFirst()->getIcon(); ?></i>
            </button>

            <button type="button"
                    id="btn-pager-prev"
                    class="btn-action-pager sp-pager-btn <?php echo $pager->getIconPrev()->getClass(); ?>"
                    aria-label="<?php echo htmlspecialchars($pager->getIconPrev()->getTitle(), ENT_QUOTES); ?>"
                    title="<?php echo htmlspecialchars($pager->getIconPrev()->getTitle(), ENT_QUOTES); ?>"
                    data-action-id="<?php echo $pager->getSourceAction()->getId(); ?>"
                    data-action-form="<?php echo $pager->getSourceAction()->getName(); ?>"
                    data-start="<?php echo $pager->getPrev(); ?>"
                    data-count="<?php echo $pager->getLimitCount(); ?>"
                    data-onclick="<?php echo $pager->getOnClick(); ?>">
                <i class="material-icons" aria-hidden="true"><?php echo $pager->getIconPrev()->getIcon(); ?></i>
            </button>
        <?php endif; ?>
        <?php if ($showPagination): ?>
            <span class="sp-pager__pages sp-tabular">
                <?php echo htmlspecialchars($pageText, ENT_QUOTES); ?>
            </span>
        <?php endif; ?>
        <?php if ($showPagination && $pager->getLimitStart() < $pager->getTotalRows() && $pager->getFirstPage() != $pager->getLastPage()): ?>
            <button type="button"
                    id="btn-pager-next"
                    class="btn-action-pager sp-pager-btn <?php echo $pager->getIconNext()->getClass(); ?>"
                    aria-label="<?php echo htmlspecialchars($pager->getIconNext()->getTitle(), ENT_QUOTES); ?>"
                    title="<?php echo htmlspecialchars($pager->getIconNext()->getTitle(), ENT_QUOTES); ?>"
                    data-action-id="<?php echo $pager->getSourceAction()->getId(); ?>"
                    data-action-form="<?php echo $pager->getSourceAction()->getName(); ?>"
                    data-start="<?php echo $pager->getNext(); ?>"
                    data-count="<?php echo $pager->getLimitCount(); ?>"
                    data-onclick="<?php echo $pager->getOnClick(); ?>">
                <i class="material-icons" aria-hidden="true"><?php echo $pager->getIconNext()->getIcon(); ?></i>
            </button>

            <button type="button"
                    id="btn-pager-last"
                    class="btn-action-pager sp-pager-btn <?php echo $pager->getIconLast()->getClass(); ?>"
                    aria-label="<?php echo htmlspecialchars($pager->getIconLast()->getTitle(), ENT_QUOTES); ?>"
                    title="<?php echo htmlspecialchars($pager->getIconLast()->getTitle(), ENT_QUOTES); ?>"
                    data-action-id="<?php echo $pager->getSourceAction()->getId(); ?>"
                    data-action-form="<?php echo $pager->getSourceAction()->getName(); ?>"
                    data-start="<?php echo $pager->getLast(); ?>"
                    data-count="<?php echo $pager->getLimitCount(); ?>"
                    data-onclick="<?php echo $pager->getOnClick(); ?>">
                <i class="material-icons" aria-hidden="true"><?php echo $pager->getIconLast()->getIcon(); ?></i>
            </button>
        <?php endif; ?>
    </div>
</div>
