<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

/** @var list<string> $issuedRecoveryCodes */
/** @var bool $showRecoveryCodeCopy */
/** @var callable $renderRecoveryCodeActions */
?>
<ul class="sp-totp-code-list" role="list" data-totp-code-list data-sensitive>
    <?php foreach ($issuedRecoveryCodes as $code): ?>
        <li><code><?= $escape($code) ?></code></li>
    <?php endforeach; ?>
</ul>
<?php if ($showRecoveryCodeCopy): ?>
    <div class="sp-totp-code-actions">
        <button type="button" class="mdl-button sp-btn-secondary" data-totp-copy-codes
                data-copied="<?= $escape(__('Recovery codes copied.')) ?>"
                data-copy-failed="<?= $escape(__('Could not copy recovery codes. Select and copy them manually.')) ?>"><?= $escape(__('Copy codes')) ?></button>
        <?php $renderRecoveryCodeActions(); ?>
    </div>
    <div role="status" data-totp-copy-status></div>
<?php endif; ?>
