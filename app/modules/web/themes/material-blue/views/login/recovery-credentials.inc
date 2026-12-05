<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;
?>
<?php if (!empty($data['primaryRequired'])): ?>
    <p><label><?= $escape(__('User')) ?> <input name="user" autocomplete="username"></label></p>
    <p><label><?= $escape(__('Password')) ?> <input name="pass" type="password" autocomplete="current-password"></label></p>
<?php endif; ?>
<?php if (!empty($data['unlockRequired'])): ?>
    <details open>
        <summary><?= $escape(__('Additional unlock credentials')) ?></summary>
        <p><label><?= $escape(__('Previous Password')) ?> <input name="oldpass" type="password" autocomplete="off"></label></p>
        <p><label><?= $escape(__('Master Password type')) ?>
            <select name="masterpass_type">
                <option value="master"><?= $escape(__('Master Password')) ?></option>
                <option value="temporary"><?= $escape(__('Temporary Master Password')) ?></option>
            </select>
        </label></p>
        <p><label><?= $escape(__('Master Password')) ?> <input name="mpass" type="password" autocomplete="off"></label></p>
    </details>
<?php endif; ?>
