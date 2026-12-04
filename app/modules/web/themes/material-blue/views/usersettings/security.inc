<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$options = $_getvar('totpOptions');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$canRegenerate = in_array('regenerate', $options['actions'], true);
$canReplace = in_array('start', $options['actions'], true);
$canEnroll = !empty($options['canEnroll']);
$canActivate = !empty($options['canActivate']);
$activeEnrollment = !empty($options['activeEnrollment']);
$mandatory = !empty($options['mandatory']);
$canDisable = !empty($options['canDisable']);
?>
<h2 class="sp-totp-recovery-title"><i class="material-icons" aria-hidden="true">security</i> <?= $escape(__('Authenticator recovery')) ?></h2>
<?php if ($_getvar('totpRetry')): ?>
    <p role="alert" tabindex="-1" autofocus><?= $escape(__('The recovery change could not be completed. Follow the available steps below.')) ?></p>
<?php endif; ?>
<?php if ($canEnroll && !empty($options['enrollCsrf'])): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-enroll-title">
    <h3 id="totp-enroll-title"><?= $escape(__('Enable authenticator')) ?></h3>
    <p><?= $escape(__('Protect your account with a time-based one-time password (TOTP) authenticator. Enter your current password to begin setup.')) ?></p>
    <form method="post" action="index.php?r=login/recovery" data-totp-management
          data-pending="<?= $escape(__('Preparing authenticator setup…')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['enrollCsrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <div class="form-control">
            <div class="mdl-textfield mdl-js-textfield">
                <label class="mdl-textfield__label" for="totp-enroll-password"><?= $escape(__('Current password')) ?></label>
                <input id="totp-enroll-password" name="enrollPassword" type="password"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       maxlength="255" autocomplete="current-password" required>
            </div>
        </div>
        <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                name="action" value="enroll-start"><?= $escape(__('Enable authenticator')) ?></button>
    </form>
</section>
<?php elseif ($canActivate && !empty($options['enrollCsrf'])): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-activate-title">
    <h3 id="totp-activate-title"><?= $escape(__('Activate authenticator')) ?></h3>
    <p><?= $escape(__('Your previously configured authenticator is stored in an inactive state. Enter your current password and a live code from that authenticator to activate it.')) ?></p>
    <form method="post" action="index.php?r=login/recovery" data-totp-management
          data-pending="<?= $escape(__('Activating authenticator…')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['enrollCsrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <div class="form-control">
            <div class="mdl-textfield mdl-js-textfield">
                <label class="mdl-textfield__label" for="totp-activate-password"><?= $escape(__('Current password')) ?></label>
                <input id="totp-activate-password" name="enrollPassword" type="password"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       maxlength="255" autocomplete="current-password" required>
            </div>
        </div>
        <div class="form-control">
            <div class="mdl-textfield mdl-js-textfield">
                <label class="mdl-textfield__label" for="totp-activate-code"><?= $escape(__('Authenticator code')) ?></label>
                <input id="totp-activate-code" name="totpCode" type="text"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       inputmode="numeric" maxlength="12" autocomplete="one-time-code" required>
            </div>
        </div>
        <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                name="action" value="activate"><?= $escape(__('Activate authenticator')) ?></button>
    </form>
</section>
<?php endif; ?>
<?php if ($activeEnrollment && $mandatory): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-mandatory-title">
    <h3 id="totp-mandatory-title"><?= $escape(__('Authenticator required')) ?></h3>
    <p><?= $escape(__('An administrator requires two-factor authentication for all Web accounts. Your authenticator cannot be disabled while this policy is active.')) ?></p>
</section>
<?php elseif ($canDisable && !empty($options['disableCsrf'])): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-disable-title">
    <h3 id="totp-disable-title"><?= $escape(__('Disable authenticator')) ?></h3>
    <p><?= $escape(__('After disabling your authenticator, you can sign in without an authenticator code.')) ?></p>
    <form method="post" action="index.php?r=login/recovery" data-totp-management data-totp-disable
          data-pending="<?= $escape(__('Disabling authenticator…')) ?>"
          data-failure="<?= $escape(__('The authenticator could not be disabled. Check its status and confirm the action again.')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['disableCsrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <p role="alert" tabindex="-1" data-totp-disable-error hidden></p>
        <label class="sp-totp-acknowledgement">
            <input type="checkbox" name="confirmDisable" value="yes" required>
            <span><?= $escape(__('I understand that disabling my authenticator will invalidate my recovery codes and sign me out of all Web sessions.')) ?></span>
        </label>
        <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action sp-totp-disable-action"
                name="action" value="disable"><?= $escape(__('Disable authenticator')) ?></button>
    </form>
</section>
<?php endif; ?>
<?php if ($activeEnrollment || $canRegenerate || $canReplace): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-codes-title">
    <h3 id="totp-codes-title"><?= $escape(__('Recovery codes')) ?></h3>
<?php if (!empty($options['usedRecoveryCode'])): ?>
    <p><?= $escape(__('You signed in with a recovery code. Replace your authenticator or regenerate your recovery codes.')) ?></p>
<?php endif; ?>
<?php if ($canRegenerate || $canReplace): ?>
    <form method="post" action="index.php?r=login/recovery" data-totp-management
          data-pending="<?= $escape(__('Updating authenticator recovery…')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['csrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <?php if ($canRegenerate): ?>
            <p><?= $escape(__('If you regenerate recovery codes, all existing recovery codes will stop working.')) ?></p>
            <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                    name="action" value="regenerate"
                    aria-haspopup="dialog"
                    data-confirm-title="<?= $escape(__('Regenerate recovery codes?')) ?>"
                    data-confirm="<?= $escape(__('Your existing recovery codes will become invalid. Save the new codes securely after regeneration.')) ?>"
                    data-confirm-label="<?= $escape(__('Regenerate codes')) ?>"
                    data-cancel="<?= $escape(__('Cancel')) ?>"><?= $escape(__('Regenerate recovery codes')) ?></button>
        <?php endif; ?>
        <?php if ($canReplace): ?>
            <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                    name="action" value="start"><?= $escape(__('Replace authenticator')) ?></button>
        <?php endif; ?>
    </form>
<?php endif; ?>
<?php if (!$canRegenerate): ?>
    <p><?= $escape(__('Sign in again and open this page within five minutes to regenerate your recovery codes.')) ?></p>
    <p><a href="index.php?r=login/logout"><?= $escape(__('Sign in again')) ?></a></p>
<?php endif; ?>
</section>
<?php endif; ?>
