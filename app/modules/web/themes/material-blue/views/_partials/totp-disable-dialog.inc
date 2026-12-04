<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<template id="totp-disable-dialog">
    <dialog class="dialog-container sp-confirmation" aria-labelledby="totp-disable-reauth-title"
            aria-describedby="totp-verification-consequence totp-disable-instructions">
        <div class="mdl-card mdl-shadow--16dp sp-modal-card">
            <form method="post" data-pending="<?= $escape(__('Disabling authenticator…')) ?>">
                <header id="totp-disable-reauth-title"><?= $escape(__('Disable authenticator')) ?></header>
                <div class="sp-modal-body sp-credential-body">
                    <p id="totp-verification-consequence" data-totp-target><?= $escape(__('Disabling your authenticator removes TOTP protection, invalidates your recovery codes, and signs you out of all Web sessions.')) ?></p>
                    <p id="totp-disable-instructions" role="status" data-totp-instructions></p>
                    <div class="sp-credential-fields">
                        <div>
                            <label for="totp-verify-password"><?= $escape(__('Current password')) ?></label>
                            <input id="totp-verify-password" type="password" class="passwordfield__no-pki"
                                   autocomplete="current-password" required autofocus data-totp-password>
                        </div>
                        <div>
                            <label for="totp-verify-code"><?= $escape(__('Authenticator code')) ?></label>
                            <input id="totp-verify-code" type="text" inputmode="numeric" autocomplete="one-time-code"
                                   pattern="[0-9]{6}" maxlength="6" required data-totp-code>
                        </div>
                    </div>
                </div>
                <div class="mdl-card__actions dialog-button-bar">
                    <button type="button" class="mdl-button sp-btn-secondary" data-totp-cancel><?= $escape(__('Cancel')) ?></button>
                    <button type="submit" class="mdl-button sp-btn-destructive"><?= $escape(__('Disable authenticator')) ?></button>
                </div>
            </form>
        </div>
    </dialog>
</template>
