<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

/** @var callable $_getvar */

use function SP\__;

$route = $_getvar('totpRoute');
$csrf = $_getvar('totpCsrf');
$data = $_getvar('totpData');
$error = $_getvar('totpError');
$qr = $_getvar('totpQr');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$isEnroll = is_array($data) && !empty($data['enrollFlow']);
$showCodes = $error === null && isset($data['codes']);
$heading = match (true) {
    $showCodes => __('Save your recovery codes'),
    $route === 'login/challenge' => __('Two-factor verification'),
    $route === 'login/enrollment' || $isEnroll => __('Set up your authenticator'),
    default => __('Authenticator recovery'),
};
?>
<div id="box-pub-noheader">
    <?php include $this->includePartial('auth-brand'); ?>
    <main id="box-login" class="box-form sp-panel round sp-recovery">
        <h1 class="sp-auth-title"><?= $escape($heading) ?></h1>
        <?php if ($error !== null): ?>
            <p role="alert"><?= $escape(__($error)) ?></p>
        <?php endif; ?>
        <?php if ($showCodes): ?>
            <?php if ($route === 'login/enrollment' || $isEnroll): ?>
                <p><?= $escape(__('Your authenticator is now enabled.')) ?></p>
                <p><?= $escape(__('Save these recovery codes securely. Each code can be used once to sign in if your authenticator is unavailable.')) ?>
                    <?= $escape(__('These codes will not be shown again.')) ?></p>
            <?php else: ?>
                <p><?= $escape(__('Save these recovery codes in a secure place. They are shown only once, and each code can be used once.')) ?></p>
            <?php endif; ?>
            <?php
            $issuedRecoveryCodes = $data['codes'];
            $showRecoveryCodeCopy = false;
            include __DIR__ . '/../_partials/recovery-codes.inc';
            ?>
        <?php elseif ($qr !== null): ?>
            <p><?= $escape(__('Scan this QR code with your authenticator, then enter the six-digit code.')) ?></p>
            <p data-sensitive><img width="216" height="216" alt="<?= $escape(__('Authenticator setup QR code')) ?>"
                                   src="data:image/png;base64,<?= $escape($qr) ?>"></p>
        <?php elseif ($error === null && !isset($data['actions'])): ?>
            <p><?= $escape(__('Authenticator recovery is unavailable.')) ?></p>
        <?php elseif ($error === null && $route === 'login/recovery'): ?>
            <p><?= $escape(__('Open the Security tab in User preferences to manage your authenticator recovery.')) ?></p>
        <?php endif; ?>

        <?php if ($csrf !== null
            && ($qr !== null || ($error === null && $route !== 'login/recovery' && isset($data['actions'])))): ?>
            <form method="post" action="index.php?r=<?= $escape($route) ?>">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <?php if ($qr !== null || $route === 'login/enrollment'): ?>
                    <input type="hidden" name="action" value="<?= $qr !== null ? ($isEnroll ? 'enroll-confirm' : 'confirm') : 'start' ?>">
                <?php endif; ?>
                <?php if ($route !== 'login/recovery') {
                    include __DIR__ . '/recovery-credentials.inc';
                } ?>
                <?php if ($qr !== null): ?>
                    <p class="mdl-textfield">
                        <label class="mdl-textfield__label" for="totp-enrollment-code"><?= $escape(__('Authenticator code')) ?></label>
                        <input id="totp-enrollment-code" class="mdl-textfield__input" name="totpCode" type="text"
                               autocomplete="one-time-code" inputmode="numeric" required>
                    </p>
                    <p><button type="submit"><?= $escape(__('Confirm authenticator')) ?></button></p>
                <?php elseif ($route === 'login/challenge'): ?>
                    <p><label><?= $escape(__('Verification method')) ?>
                        <select name="action">
                            <option value="authenticator"><?= $escape(__('Authenticator code')) ?></option>
                            <option value="recover"><?= $escape(__('Recovery code')) ?></option>
                        </select>
                    </label></p>
                    <p id="totp-authenticator-help"><?= $escape(__('Enter the six-digit code from your authenticator app.')) ?></p>
                    <p id="totp-recovery-help"><?= $escape(__('For the recovery method, enter the full recovery code, including hyphens. Each recovery code works once.')) ?></p>
                    <p class="mdl-textfield">
                        <label class="mdl-textfield__label" for="totp-verification-code"><?= $escape(__('Verification code')) ?></label>
                        <input id="totp-verification-code" class="mdl-textfield__input" name="verificationCode" type="text" autocomplete="one-time-code"
                               aria-describedby="totp-authenticator-help totp-recovery-help" required>
                    </p>
                    <p><button type="submit"><?= $escape(__('Sign in')) ?></button></p>
                <?php else: ?>
                    <p><?= $escape(__('Two-factor authentication is required for your account. Set up an authenticator before you can access sysPass.')) ?></p>
                    <p><button type="submit"><?= $escape(__('Set up a new authenticator')) ?></button></p>
                <?php endif; ?>
            </form>
        <?php elseif (isset($data['codes']) && $route !== 'login/recovery'): ?>
            <div class="sp-auth-actions">
                <a class="mdl-button sp-btn-primary sp-auth-primary" href="index.php"><?= $escape(__('Continue to sysPass')) ?></a>
            </div>
        <?php elseif ($route !== 'login/recovery' && ($error !== null || !isset($data['actions']))): ?>
            <p><a href="index.php?r=login/logout&amp;forced=1"><?= $escape(__('Return to sign-in')) ?></a></p>
        <?php endif; ?>
        <?php if ($route === 'login/recovery'): ?>
            <p><a href="index.php?r=userSettingsManager/index&amp;tab=security"><?= $escape(__('Back to Security')) ?></a></p>
        <?php endif; ?>
    </main>
</div>
