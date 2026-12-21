<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

/** @var callable $_render */
$options = $_getvar('totpOptions');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$canRegenerate = in_array('regenerate', $options['actions'], true) && !empty($options['regenerateCsrf']);
$canReplace = in_array('start', $options['actions'], true);
$canEnroll = !empty($options['canEnroll']) && !empty($options['enrollCsrf']);
$canActivate = !empty($options['canActivate']) && !empty($options['enrollCsrf']);
$activeEnrollment = !empty($options['activeEnrollment']);
$mandatory = !empty($options['mandatory']);
$canDisable = !empty($options['canDisable']);
$renderFeedback = static function (bool $showActions, bool $enrollment = false, bool $activation = false) use ($escape, $_render): void {
    include __DIR__ . '/recovery-feedback.inc';
};
?>
<h2 class="sp-settings-heading" tabindex="-1" data-totp-security-heading<?= $activeEnrollment ? ' data-totp-active-enrollment' : '' ?>><i class="material-icons" aria-hidden="true">security</i> <?= $escape(__('Authenticator')) ?></h2>
<?php if ($_getvar('totpRetry')): ?>
    <p role="alert" tabindex="-1" autofocus><?= $escape(__('The recovery change could not be completed. Follow the available steps below.')) ?></p>
<?php endif; ?>
<?php if ($canActivate): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-activate-title" data-totp-recovery-codes data-totp-enrollment>
    <h3 id="totp-activate-title" data-totp-setup-copy><?= $escape(__('Activate authenticator')) ?></h3>
    <p data-totp-setup-copy><?= $escape(__('Your previously configured authenticator is stored in an inactive state. Enter your current password and a live code from that authenticator to activate it.')) ?></p>
    <form method="post" action="index.php?r=login/recovery" data-totp-management
          data-pending="<?= $escape(__('Activating authenticator…')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['enrollCsrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <div class="form-control">
            <div class="mdl-textfield mdl-js-textfield">
                <label class="mdl-textfield__label" for="totp-activate-password"><?= $escape(__('Current password')) ?></label>
                <input id="totp-activate-password" name="enrollPassword" type="password"
                       class="mdl-textfield__input mdl-color-text--indigo-400 passwordfield__no-pki"
                       maxlength="255" autocomplete="current-password" required>
            </div>
        </div>
        <div class="form-control">
            <div class="mdl-textfield mdl-js-textfield">
                <label class="mdl-textfield__label" for="totp-activate-code"><?= $escape(__('Authenticator code')) ?></label>
                <input id="totp-activate-code" name="totpCode" type="text"
                       class="mdl-textfield__input mdl-color-text--indigo-400"
                       inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" required>
            </div>
        </div>
        <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                name="action" value="activate"><?= $escape(__('Activate authenticator')) ?></button>
    </form>
    <?php $renderFeedback(true, activation: true); ?>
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
<?php if ($canEnroll || $activeEnrollment || $canRegenerate || $canReplace): ?>
<section class="sp-totp-recovery-group" aria-labelledby="totp-codes-title" data-totp-recovery-codes<?= $canEnroll ? ' data-totp-enrollment' : '' ?>>
    <h3 id="totp-codes-title"<?= $canEnroll ? ' data-totp-setup-copy' : ' tabindex="-1" data-totp-codes-heading' ?>><?= $escape($canEnroll ? __('Enable authenticator') : __('Recovery codes')) ?></h3>
<?php if (!empty($options['usedRecoveryCode'])): ?>
    <p data-totp-recovery-notice><?= $escape(__('You signed in with a recovery code. Replace your authenticator or regenerate your recovery codes.')) ?></p>
<?php endif; ?>
<?php if ($canEnroll || $canRegenerate || $canReplace): ?>
    <form method="post" action="index.php?r=login/recovery" data-totp-management
          data-pending="<?= $escape($canEnroll ? __('Enabling authenticator…') : __('Updating authenticator recovery…')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options[$canEnroll ? 'enrollCsrf' : 'csrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <?php if ($canEnroll || $canReplace): ?>
        <!-- Keep confirmation as the default submit action when the authenticator code field is enabled. -->
        <section aria-labelledby="totp-setup-heading" data-totp-setup hidden>
            <h4 id="totp-setup-heading" class="sp-totp-subheading" tabindex="-1"><?= $escape(__('Set up your new authenticator')) ?></h4>
            <p><?= $escape(__('Scan this QR code with your authenticator, then enter the six-digit code.')) ?></p>
            <?php if (!$canEnroll): ?>
            <p><?= $escape(__('Confirming the new authenticator replaces your current authenticator and invalidates your existing recovery codes.')) ?></p>
            <?php endif; ?>
            <p class="sp-totp-setup-qr" data-sensitive><img width="216" height="216" alt="<?= $escape(__('Authenticator setup QR code')) ?>"></p>
            <input type="hidden" name="<?= $canEnroll ? 'enrollmentCandidate' : 'replacementCandidate' ?>" data-totp-setup-candidate disabled>
            <div class="sp-credential-fields">
                <div class="mdl-textfield">
                    <label for="totp-setup-code"><?= $escape(__('Authenticator code')) ?></label>
                    <input id="totp-setup-code" class="mdl-textfield__input" name="totpCode" type="text"
                           inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}"
                           placeholder=" " required disabled>
                </div>
            </div>
            <div class="sp-totp-code-actions">
                <button type="submit" class="mdl-button sp-btn-primary"
                        name="action" value="<?= $canEnroll ? 'enroll-confirm' : 'confirm' ?>"><?= $escape(__('Confirm authenticator')) ?></button>
                <button type="button" class="mdl-button sp-btn-secondary" data-totp-setup-cancel><?= $escape(__('Cancel')) ?></button>
            </div>
        </section>
        <?php endif; ?>
        <div data-totp-recovery-actions>
        <?php if ($canEnroll): ?>
            <p><?= $escape(__('Protect your account with a time-based one-time password (TOTP) authenticator. Enter your current password to begin setup.')) ?></p>
            <div class="sp-credential-fields">
                <div>
                    <label for="totp-enroll-password"><?= $escape(__('Current password')) ?></label>
                    <input id="totp-enroll-password" name="enrollPassword" type="password" class="passwordfield__no-pki"
                           maxlength="255" autocomplete="current-password" required>
                </div>
            </div>
            <button type="submit" class="mdl-button sp-btn-primary sp-totp-form-action"
                    name="action" value="enroll-start"><?= $escape(__('Enable authenticator')) ?></button>
        <?php elseif ($canRegenerate): ?>
            <p><?= $escape(__('If you regenerate recovery codes, all existing recovery codes will stop working.')) ?></p>
            <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                    name="action" value="regenerate"
                    aria-haspopup="dialog"
                    data-regenerate-csrf="<?= $escape($options['regenerateCsrf']) ?>"
                    data-verification-title="<?= $escape(__('Verify recovery-code regeneration')) ?>"
                    data-verification-pending="<?= $escape(__('Regenerating recovery codes…')) ?>"
                    data-confirm-title="<?= $escape(__('Regenerate recovery codes?')) ?>"
                    data-confirm="<?= $escape(__('Your existing recovery codes will become invalid. Save the new codes securely after regeneration.')) ?>"
                    data-confirm-label="<?= $escape(__('Regenerate codes')) ?>"
                    data-cancel="<?= $escape(__('Cancel')) ?>"><?= $escape(__('Regenerate recovery codes')) ?></button>
        <?php endif; ?>
        <?php if ($canReplace): ?>
            <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                    name="action" value="start"><?= $escape(__('Replace authenticator')) ?></button>
        <?php endif; ?>
        </div>
    </form>
<?php endif; ?>
    <?php $renderFeedback($canEnroll || $canRegenerate || $canReplace, enrollment: $canEnroll); ?>
</section>
<?php endif; ?>
