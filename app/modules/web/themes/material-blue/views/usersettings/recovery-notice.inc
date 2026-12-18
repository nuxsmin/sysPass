<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="sp-recovery-notice" data-totp-recovery-notice>
    <div class="sp-alert sp-alert--warning">
        <i class="material-icons sp-alert__icon" aria-hidden="true">warning</i>
        <div class="sp-alert__body">
            <div class="sp-recovery-notice__message" data-totp-recovery-message>
                <strong class="sp-alert__title"><?= $escape(__('You signed in using a recovery code.')) ?></strong>
                <p class="sp-alert__text"><?= $escape(__('Replace your authenticator or regenerate your recovery codes in Security.')) ?></p>
            </div>
            <button type="button" class="btn-action mdl-button sp-btn-secondary sp-recovery-notice__action"
                    data-totp-recovery-action="<?= $escape(__('Open Security')) ?>"
                    data-onclick="user/showSettings" data-action-route="userSettingsManager/index" data-tab="security">
                <?= $escape(__('Open Security')) ?>
            </button>
        </div>
    </div>
    <div class="sp-recovery-notice__status" role="status"></div>
</div>
