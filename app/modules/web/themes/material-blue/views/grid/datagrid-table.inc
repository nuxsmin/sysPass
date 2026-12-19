<?php
/** @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
/**
 * @var DataGridTab $data
 * @var \SP\Modules\Web\Mvc\View\TemplateInterface $this
 * @var DataGridAction|DataGridActionSearch $action
 * @var callable $_getvar
 */

use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\DataGridTab;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Mvc\View\Template;

use function SP\__;

if (!isset($data)) {
    $data = $_getvar('data');
}
$hasStatus = isset($data->getRowAdditionTemplates()[DataGridInterface::ROW_SLOT_STATUS]);
$selectable = !in_array($data->getId(), ['tblEventLog', 'tblTracks'], true);
?>
    <div class="sp-table-scroll" role="region" tabindex="0" aria-label="<?php echo __('Results'); ?>">
        <table class="mdl-data-table mdl-js-data-table<?= $selectable ? ' mdl-data-table--selectable' : '' ?> table-responsive data-table<?= $hasStatus ? ' sp-table-with-status' : '' ?>"
               data-select-all-label="<?php echo htmlspecialchars(__('Select all rows'), ENT_QUOTES); ?>"
               data-select-row-label="<?php echo htmlspecialchars(__('Select row'), ENT_QUOTES); ?>">
            <thead>
            <tr>
                <?php foreach ($data->getHeader()->getHeaders() as $header): ?>
                    <th scope="col" class="mdl-data-table__cell--non-numeric"><?php echo $header; ?></th>
                <?php endforeach; ?>
                <?php if ($data->getDataActionsCount() > 0): ?>
                    <th class="mdl-data-table__cell--non-numeric">&nbsp;</th>
                <?php endif; ?>
            </tr>
            </thead>
            <tbody id="data-rows-<?php echo $data->getId(); ?>">
            <?php if ($data->getId() === 'tblNotifications' && $_getvar('notificationEmpty')): ?>
                <tr><td colspan="<?php echo count($data->getHeader()->getHeaders()) + ($data->getDataActionsCount() > 0 ? 1 : 0); ?>"><?php
                    echo $_getvar('notificationFiltered') ? __('No notifications match your filters.') : __('No notifications found.');
                ?></td></tr>
            <?php endif; ?>
            <?php include $data->getDataRowTemplate(); ?>
            </tbody>
        </table>
    </div>

    <!-- Pager -->
<?php include $data->getDataPagerTemplate(); ?>
