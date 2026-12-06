<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

use function SP\__;

$backLabel = $escape(__('Back'));
?>
<div class="tab-actions">
    <ul>
        <li>
            <button type="button" class="btn-back mdl-button sp-btn-secondary sp-config-secondary-action"
                    <?php if (isset($backId)): ?>id="<?= $escape($backId) ?>"<?php endif; ?>
                    aria-label="<?= $backLabel ?>">
                <i class="material-icons md-18" aria-hidden="true"><?= $escape($icons->back()->getIcon()) ?></i>
                <?= $backLabel ?>
            </button>
        </li>
    </ul>
</div>
