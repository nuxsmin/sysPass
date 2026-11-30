<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

/** @var callable $_getvar */
?>
<link rel="stylesheet" href="app/modules/web/themes/material-blue/css/material.min.css">
<link rel="stylesheet" href="app/modules/web/themes/material-blue/css/material-custom.min.css">
<link rel="stylesheet" href="app/modules/web/themes/material-blue/css/styles.min.css">
<link rel="stylesheet" href="app/modules/web/themes/material-blue/css/recovery.css">
<div id="box-pub-noheader">
    <div class="sp-auth-brand">
        <img class="sp-auth-logo" src="public/images/brand/syspass-stacked-primary.svg"
             alt="<?php echo htmlspecialchars($_getvar('app_name'), ENT_QUOTES); ?>">
    </div>
    <main id="box-login" class="box-form sp-panel round sp-recovery">
        <h1 class="sp-auth-title"><?php echo $_getvar('recoveryHeading'); ?></h1>
        <?php echo $_getvar('recoveryContent'); ?>
    </main>
</div>
