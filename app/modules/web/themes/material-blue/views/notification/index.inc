<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

/** @var callable $_render */
?>
<div class="sp-management-tabs">
    <h5 class="datagrid-header-title"><?= htmlspecialchars(__('Notifications'), ENT_QUOTES) ?></h5>
    <?= $_render('grid', 'grid') ?>
</div>
