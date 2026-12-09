<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

if ($showActions): ?>
    <span hidden data-totp-departure
          data-unsaved="<?= $escape(__('Leave Security? Any recovery codes you have not saved will be discarded.')) ?>"
          data-pending="<?= $escape(__('Wait for the authenticator change to finish before leaving Security.')) ?>"></span>
    <p role="alert" tabindex="-1" data-totp-recovery-error hidden
       data-retry="<?= $escape(__('The recovery change could not be completed. Follow the available steps below.')) ?>"
       data-discarded="<?= $escape(__('The authenticator change completed, but the new recovery codes were discarded. Sign in again to generate a new set.')) ?>"
       data-regeneration-discarded="<?= $escape(__('The new recovery codes were discarded. Select Regenerate recovery codes to generate a new set.')) ?>"
       data-unconfirmed="<?= $escape(__('Regeneration could not be confirmed. Existing codes may no longer work. Select Regenerate recovery codes to try again.')) ?>"
       data-setup-unconfirmed="<?= $escape(match (true) {
           $activation => __('Activation could not be confirmed. Sign in again to check whether the authenticator was activated.'),
           $enrollment => __('Enrollment could not be confirmed. Sign in again to check whether the authenticator was enabled.'),
           default => __('Replacement could not be confirmed. Try signing in with the new authenticator.'),
       }) ?>"></p>
    <div data-totp-issued-codes data-sensitive hidden>
        <?php $resultHeadingTag = ($activation || $enrollment) ? 'h3' : 'h4'; ?>
        <<?= $resultHeadingTag ?><?= $activation ? ' id="totp-activation-result"' : ($enrollment ? ' id="totp-enrollment-result"' : '') ?>
            class="sp-totp-subheading" tabindex="-1" data-totp-issued-heading><?= $escape(__('New recovery codes')) ?></<?= $resultHeadingTag ?>>
        <?php if ($activation || $enrollment): ?>
        <div role="status" data-totp-confirmation="<?= $escape($activation ? __('Your authenticator is now active.') : __('Your authenticator is now enabled.')) ?>"></div>
        <?php endif; ?>
        <p><?= $escape(__('Save these recovery codes in a secure place. They are shown only once, and each code can be used once.')) ?></p>
        <?php
        $issuedRecoveryCodes = [];
        $showRecoveryCodeCopy = true;
        $renderRecoveryCodeActions = static function () use ($escape): void { ?>
            <button type="button" class="mdl-button sp-btn-primary" data-totp-codes-done><?= $escape(__('Done')) ?></button>
        <?php };
        include __DIR__ . '/../_partials/recovery-codes.inc';
        ?>
    </div>
<?php endif; ?>
<?php if ($enrollment || $activation): ?>
    <div data-totp-enrollment-complete hidden>
        <p role="status" data-totp-enrollment-status
           data-pending="<?= $escape(__('Refreshing Security…')) ?>"
           data-failure="<?= $escape(__('Security could not be refreshed.')) ?>"></p>
        <button type="button" class="mdl-button sp-btn-secondary" data-totp-security-refresh><?= $escape(__('Refresh Security')) ?></button>
    </div>
<?php endif; ?>
    <div data-totp-sign-in<?= $showActions ? ' hidden' : '' ?>>
        <?php if (!$enrollment && !$activation): ?>
        <p><?= $escape(__('Sign in again to continue managing your authenticator.')) ?></p>
        <?php endif; ?>
        <p><a href="index.php?r=login/logout&amp;forced=1"><?= $escape(__('Sign in again')) ?></a></p>
    </div>
