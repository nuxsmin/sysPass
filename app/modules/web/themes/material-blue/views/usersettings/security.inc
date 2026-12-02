<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$options = $_getvar('totpOptions');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$canRegenerate = in_array('regenerate', $options['actions'], true);
$canReplace = in_array('start', $options['actions'], true);
?>
<div class="titleNormal"><i class="material-icons">security</i> <?= $escape(__('Authenticator recovery')) ?></div>
<?php if ($_getvar('totpRetry')): ?>
    <p role="alert" tabindex="-1" autofocus><?= $escape(__('The recovery change could not be completed. Follow the available steps below.')) ?></p>
<?php endif; ?>
<?php if (in_array('disable', $options['actions'], true)): ?>
    <form method="post" action="index.php?r=login/recovery" data-totp-management data-totp-disable
          data-pending="<?= $escape(__('Disabling authenticator…')) ?>"
          data-failure="<?= $escape(__('The authenticator could not be disabled. Check its status and sign in again before retrying.')) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($options['csrf']) ?>">
        <div role="status" class="sp-totp-progress" data-totp-progress></div>
        <p role="alert" tabindex="-1" data-totp-disable-error hidden></p>
        <p><label>
            <input type="checkbox" name="confirmDisable" value="yes" required>
            <?= $escape(__('Disable my authenticator and recovery codes, sign me out of all web sessions, and allow my next sign-in without an authenticator.')) ?>
        </label></p>
        <button type="submit" class="mdl-button sp-btn-secondary sp-totp-form-action"
                name="action" value="disable"><?= $escape(__('Disable authenticator')) ?></button>
    </form>
<?php elseif (!empty($options['activeEnrollment'])): ?>
    <p><?= $escape(__('To disable your authenticator, sign in with a sysPass or LDAP password and your authenticator, then return to Security within five minutes. Browser sign-in cannot authorize this change.')) ?></p>
<?php endif; ?>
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
                    data-confirm="<?= $escape(__('Regenerate recovery codes and invalidate the existing codes?')) ?>"><?= $escape(__('Regenerate recovery codes')) ?></button>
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
