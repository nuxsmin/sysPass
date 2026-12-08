<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

/** @var callable $_getvar */

use function SP\__;
?>
<option value=""<?= $_getvar('themeMode') === null ? ' selected' : '' ?>><?= __('Use site appearance') ?></option>
<?php foreach (['light' => __('Light'), 'dark' => __('Dark'), 'auto' => __('System')] as $value => $label): ?>
    <option value="<?= $value ?>"<?= $_getvar('themeMode') === $value ? ' selected' : '' ?>>
        <?= htmlspecialchars($label, ENT_QUOTES) ?>
    </option>
<?php endforeach; ?>
