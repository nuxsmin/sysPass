<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$status = $rowAddition;
?>
<span class="sp-totp-status sp-totp-status--<?= $escape($status['status']) ?>" data-totp-status tabindex="-1"><?= $escape($status['label']) ?></span>
