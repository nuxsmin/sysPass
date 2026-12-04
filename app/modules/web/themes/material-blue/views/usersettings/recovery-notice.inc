<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<p role="status" data-totp-recovery-notice>
    <?= $escape(__('You signed in with a recovery code. Replace your authenticator or regenerate your recovery codes.')) ?>
    <button type="button" class="btn-action mdl-button"
            data-onclick="user/showSettings" data-action-route="userSettingsManager/index" data-tab="security">
        <?= $escape(__('Open Security')) ?>
    </button>
</p>
