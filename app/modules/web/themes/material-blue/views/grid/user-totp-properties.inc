<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$status = $dataGridData->totpStatus[$itemId];
$pending = __('TOTP setup pending');
$statusLabel = match ($status) {
    'active' => __('TOTP active'),
    'inactive' => __('TOTP inactive'),
    'pending' => $pending,
    'unenrolled' => __('TOTP not enrolled'),
    default => __('TOTP status unavailable'),
};
?>
<div data-totp-row>
    <span data-totp-status tabindex="-1"><?= $escape($statusLabel) ?></span>
    <?php if ($dataGridData->totpCsrf !== null && (int)$itemId !== $dataGridData->actorId
        && in_array($status, ['active', 'inactive'], true)): ?>
        <div data-totp-controls
             data-csrf="<?= $escape($dataGridData->totpCsrf) ?>"
             data-login="<?= $escape($dataItem->login) ?>"
             data-pending="<?= $escape(__('Updating authenticator recovery…')) ?>"
             data-failure="<?= $escape(__('The update could not be confirmed. Refresh the Users results and try again.')) ?>"
             data-setup-pending="<?= $escape($pending) ?>">
            <?php if ($status === 'active'): ?>
            <button type="button" class="mdl-button" data-totp-action="revoke-codes"
                    data-confirm="<?= $escape(sprintf(__('Revoke the recovery codes for %s? Their authenticator will still work. They must generate replacement recovery codes in Security.'), $dataItem->login)) ?>"
                    data-success="<?= $escape(__('Recovery codes revoked. The user can generate replacement codes in Security.')) ?>">
                <?= $escape(__('Revoke recovery codes')) ?>
            </button>
            <?php endif; ?>
            <button type="button" class="mdl-button" data-totp-action="reset-user"
                    data-confirm="<?= $escape(sprintf(__('Reset the authenticator for %s? Their authenticator and recovery codes will stop working. They must re-enroll at sign-in.'), $dataItem->login)) ?>"
                    data-success="<?= $escape(__('Authenticator reset. The user must re-enroll at sign-in.')) ?>">
                <?= $escape(__('Reset authenticator')) ?>
            </button>
        </div>
    <?php endif; ?>
</div>
