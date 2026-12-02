<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$property = $rowAddition;
?>
<span class="sp-totp-status sp-totp-status--<?= $escape($property['status']) ?>" data-totp-status tabindex="-1">
    <?php if ($property['icon'] !== null): ?>
        <i class="material-icons" aria-hidden="true"><?= $escape($property['icon']) ?></i>
    <?php endif; ?>
    <?= $escape($property['label']) ?>
</span>
