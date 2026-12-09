<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

/** @var callable $_getvar */
?>
<div class="sp-auth-brand">
    <?php foreach (['light' => 'primary', 'dark' => 'reversed'] as $scheme => $variant): ?>
        <img class="sp-auth-logo sp-brand-variant--<?= $scheme ?>"
             src="<?= htmlspecialchars($_getvar('logo_stacked_' . $variant), ENT_QUOTES) ?>"
             alt="<?= htmlspecialchars($_getvar('app_name'), ENT_QUOTES) ?>"/>
    <?php endforeach; ?>
    <?php if (isset($authBrandHeading)): ?>
        <h1 class="sp-auth-title"><?= htmlspecialchars($authBrandHeading, ENT_QUOTES) ?></h1>
    <?php endif; ?>
</div>
