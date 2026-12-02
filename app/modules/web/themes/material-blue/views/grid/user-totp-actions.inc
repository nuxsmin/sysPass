<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$actionGroup = $rowAddition;
$controlsId = uniqid('user-security-', true);
?>
<button type="button" class="sp-row-action" data-totp-trigger
        popovertarget="<?= $controlsId ?>" aria-label="<?= $escape($actionGroup['label']) ?>"
        title="<?= $escape($actionGroup['title']) ?>"
        data-pending="<?= $escape($actionGroup['pending']) ?>">
    <i class="material-icons" aria-hidden="true"><?= $escape($actionGroup['icon']) ?></i>
</button>
<div id="<?= $controlsId ?>" class="sp-totp-actions" popover role="group"
     aria-label="<?= $escape($actionGroup['label']) ?>" data-totp-controls
     data-csrf="<?= $escape($actionGroup['csrf']) ?>" data-login="<?= $escape($actionGroup['login']) ?>"
     data-disable-csrf="<?= $escape($actionGroup['disableCsrf']) ?>"
     data-setup-pending="<?= $escape($actionGroup['setupPending']) ?>"
     data-cancel="<?= $escape($actionGroup['cancel']) ?>"
     data-failure="<?= $escape($actionGroup['failure']) ?>">
    <div class="sp-totp-actions__label"><?= $escape($actionGroup['title']) ?></div>
    <?php foreach ($actionGroup['actions'] as $totpAction): ?>
        <button type="button" class="mdl-button" data-totp-action="<?= $escape($totpAction['name']) ?>"
                data-confirm-label="<?= $escape($totpAction['confirmLabel']) ?>"
                data-confirm="<?= $escape($totpAction['confirm']) ?>"
                data-success="<?= $escape($totpAction['success']) ?>">
            <?= $escape($totpAction['label']) ?>
        </button>
    <?php endforeach; ?>
</div>
