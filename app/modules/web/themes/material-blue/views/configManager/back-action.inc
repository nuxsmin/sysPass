<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

use function SP\__;

$backEscape = isset($escape) && is_callable($escape)
    ? $escape
    : static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$backLabel = $backEscape(__('Back'));
?>
<div class="tab-actions">
    <ul>
        <li>
            <button type="button" class="btn-back mdl-button sp-btn-secondary sp-config-secondary-action"
                    <?php if (isset($backId)): ?>id="<?= $backEscape($backId) ?>"<?php endif; ?>
                    aria-label="<?= $backLabel ?>">
                <i class="material-icons md-18" aria-hidden="true"><?= $backEscape($icons->back()->getIcon()) ?></i>
                <?= $backLabel ?>
            </button>
        </li>
    </ul>
</div>
