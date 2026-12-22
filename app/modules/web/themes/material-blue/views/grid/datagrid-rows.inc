<?php
/**
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * @var SP\Modules\Web\Html\DataGrid\DataGridTab $data
 * @var TemplateInterface $this
 * @var callable $_getvar
 */

use SP\Domain\Common\Providers\Html;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

if (!isset($data)) {
    $data = $_getvar('data');
}

$dataGridData = $data->getData();
$rowAdditionTemplates = $data->getRowAdditionTemplates();
?>

<!-- Rows -->
<?php
if ($dataGridData->getDataCount() > 0):
    $numFields = count($data->getData()->getDataRowSources());
    foreach ($dataGridData->getData() as $dataIndex => $dataItem):
        $itemId = $dataItem->{$dataGridData->getDataRowSourceId()};
        $rowAdditions = $dataGridData->getRowAdditions($itemId);
        ?>
        <tr data-item-id="<?php echo $itemId; ?>">
            <?php
            foreach ($dataGridData->getDataRowSources() as $rowSrc): ?>
                <?php
                if ($rowSrc['isMethod'] === true
                    && method_exists($dataItem, $rowSrc['name'])
                ):
                    $value = $dataItem->{$rowSrc['name']}();
                else:
                    $value = $dataItem->{$rowSrc['name']};
                endif;

                if ($rowSrc['filter'] !== null):
                    $value = $rowSrc['filter']($value);
                endif;

                if (!empty($value) || ($data->getId() === 'tblItemPreset' && $rowSrc['name'] === 'priority' && ($value === 0 || $value === '0'))):
                    if ($rowSrc['truncate'] === true):
                        $value = Html::truncate($value, intdiv(150, $numFields));
                    endif;
                    if ($data->getId() === 'tblNotifications'):
                        $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    endif;
                else:
                    $value = '&nbsp;';
                endif;
                ?>
                <td class="cell-data"><?php
                    echo $value; ?></td>
            <?php
            endforeach; ?>

            <?php
            $rowIcons = $dataGridData->getDataRowSourcesWithIcon();

            if (count($rowIcons) > 0): ?>
                <td class="cell-nodata">
                    <?php if ($data->getId() === 'tblNotifications'): ?>
                        <span><?php echo htmlspecialchars($dataItem->checked ? __('Read') : __('Unread'), ENT_QUOTES); ?></span>
                        <?php if ($dataItem->sticky): ?>
                            <span><?php echo htmlspecialchars(__('Cannot be dismissed'), ENT_QUOTES); ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php
                    foreach ($rowIcons as $rowSrcIcon): ?>
                        <?php
                        if ($dataItem->{$rowSrcIcon['field']} == $rowSrcIcon['value']): ?>
                            <i class="material-icons <?php
                            echo $rowSrcIcon['icon']->getClass(); ?>"
                               <?php if ($data->getId() === 'tblItemPreset'): ?>role="img" aria-label="<?php echo htmlspecialchars($rowSrcIcon['icon']->getTitle(), ENT_QUOTES); ?>"<?php endif; ?>
                               title="<?php
                               echo $rowSrcIcon['icon']->getTitle(); ?>"><?php
                                echo $rowSrcIcon['icon']->getIcon(); ?></i>
                        <?php
                        endif; ?>
                    <?php
                    endforeach; ?>
                </td>
            <?php
            endif; ?>

            <?php
            $slot = DataGridInterface::ROW_SLOT_STATUS;
            if (isset($rowAdditionTemplates[$slot])): ?>
                <td class="cell-data cell-status">
                    <?php if (isset($rowAdditions[$slot])) {
                        $rowAddition = $rowAdditions[$slot];
                        include $rowAdditionTemplates[$slot];
                    } ?>
                </td>
            <?php endif; ?>

            <?php
            if ($data->getDataActionsCount() > 0): ?>
                <td class="cell-actions">
                    <div>
                        <?php
                        foreach ($data->getDataActions() as $action):
                            if (!$action->isSkip()):
                                $actionUid = uniqid('btn-action-', true);
                                $filter = $action->getFilterRowSource();

                                if ($filter !== null):
                                    /** @var array $filter */
                                    foreach ($filter as $f):
                                        if ($dataItem->{$f['field']} == $f['value']):
                                            continue 2;
                                        endif;
                                    endforeach;
                                endif;

                                if ($action->getRuntimeData() !== null) :
                                    $nodeData = array_merge($action->getData(), $action->getRuntimeData()($dataItem));
                                else:
                                    $nodeData = $action->getData();
                                endif;
                                ?>
                                <button type="button" id="<?php
                                echo $actionUid; ?>"
                                   class="btn-action sp-row-action<?php
                                   echo $action->getType() === DataGridActionType::DELETE_ITEM ? ' sp-row-action--destructive' : ''; ?>"
                                   aria-label="<?php echo htmlspecialchars($action->getTitle() ?? $action->getIcon()->getTitle() ?? '', ENT_QUOTES); ?>"
                                   data-item-id="<?php
                                   echo $itemId; ?>"
                                   data-onclick="<?php
                                   echo $action->getOnClick(); ?>"
                                    <?php
                                    foreach ($nodeData as $dataName => $dataValue):
                                        echo 'data-', $dataName, '=', '"', $dataValue, '"';
                                    endforeach; ?>><i class="material-icons <?php echo $action->getIcon()->getClass(); ?>" aria-hidden="true"><?php
                                    echo $action->getIcon()->getIcon(); ?></i></button>
                                <?php if ($action->getOnClick() === 'file/download'): ?>
                                    <span class="mdl-typography--caption" role="status" aria-atomic="true" data-file-download-status></span>
                                <?php endif; ?>
                                <span
                                        for="<?php
                                        echo $actionUid; ?>"
                                        class="mdl-tooltip mdl-tooltip--top"><?php
                                    echo $action->getTitle(); ?></span>
                            <?php
                            endif; ?>
                        <?php
                        endforeach; ?>
                        <?php
                        $slot = DataGridInterface::ROW_SLOT_ACTIONS;
                        if (isset($rowAdditions[$slot], $rowAdditionTemplates[$slot])) {
                            $rowAddition = $rowAdditions[$slot];
                            include $rowAdditionTemplates[$slot];
                        } ?>
                    </div>
                </td>
            <?php
            endif; ?>
        </tr>
    <?php
    endforeach; ?>
<?php
endif; ?>
