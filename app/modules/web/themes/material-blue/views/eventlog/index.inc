<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

/** @var callable $_render */
?>
<h5 class="datagrid-header-title"><?= htmlspecialchars(__('Event Log'), ENT_QUOTES) ?></h5>
<?= $_render('grid', 'grid') ?>
