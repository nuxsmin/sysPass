<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
/**
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$themeMode = $_getvar('themeMode');
?>
<!DOCTYPE html>
<html lang="<?php
echo $_getvar('lang'); ?>">
<head>
    <title><?php
        printf('%s :: %s', $_getvar('app_name'), $_getvar('app_desc')); ?></title>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php foreach ($_getvar('themeColors') as $scheme => $color):
        $media = $themeMode === 'auto' ? "(prefers-color-scheme: $scheme)" : ($themeMode === $scheme ? 'all' : 'not all');
        ?>
        <meta name="theme-color" content="<?= htmlspecialchars($color, ENT_QUOTES) ?>"
              data-theme-color="<?= htmlspecialchars($scheme, ENT_QUOTES) ?>"
              media="<?= htmlspecialchars($media, ENT_QUOTES) ?>"/>
    <?php endforeach; ?>
    <link rel="icon" href="<?php echo $_getvar('favicon_ico'); ?>" sizes="any"/>
    <link rel="icon" type="image/svg+xml" href="<?php echo $_getvar('favicon_svg'); ?>"/>
    <link rel="apple-touch-icon" sizes="180x180" href="<?php echo $_getvar('apple_touch_icon'); ?>"/>
    <link rel="manifest" href="<?php echo $_getvar('manifest_url'); ?>"/>
    <?php
    foreach ($_getvar('cssLinks') as $cssLink) : ?>
        <link rel="stylesheet" href="<?php
        echo $cssLink; ?>"/>
    <?php
    endforeach; ?>
</head>
<body class="sp-app <?php
echo $_getvar('page'); ?>" data-theme="<?= htmlspecialchars($themeMode, ENT_QUOTES) ?>">
<?php if ($_getvar('loggedIn') && !$_getvar('suppressScripts')): ?>
<script>
    window.addEventListener('pagehide', function (event) {
        if (event.isTrusted && event.persisted) {
            // A cached authenticated page must stay hidden until the server rechecks access.
            document.body.style.setProperty('display', 'none', 'important');
        }
    });
    window.addEventListener('pageshow', function (event) {
        if (event.isTrusted && event.persisted) {
            document.body.replaceChildren();
            window.location.reload();
        }
    });
</script>
<?php endif; ?>
<div id="wrap"<?= $_getvar('useFixedHeader') && $_getvar('useMenu') && $_getvar('loggedIn')
    ? ' class="sp-fixed-header-shell"' : '' ?>>
    <noscript>
        <div id="nojs"><?php
            echo __('Javascript is needed in order to run correctly'); ?></div>
    </noscript>

    <div id="wrap-loading">
        <div id="loading"
             class="mdl-spinner mdl-spinner--single-color mdl-js-spinner"></div>
        <div id="taskStatus"></div>
    </div>

    <div id="container"
         class="<?php
         echo $_getvar('page'); ?>"
         data-page="<?php
         echo $_getvar('page'); ?>"
         data-upgraded="<?php
         echo (int)$_getvar('upgraded'); ?>">
        <?php
        if ($_getvar('useFixedHeader')) :
            include $this->includePartial('fixed-header');
        else :
            foreach ($this->getContentTemplates() as $template) :
                include $template;
            endforeach;
        endif;
        ?>
    </div> <!-- Close container -->

    <?php
    include $this->includePartial('footer'); ?>
</div> <!-- Close wrap -->
<?php if ($_getvar('useFixedHeader')): ?>
    <?php include $this->includePartial('totp-disable-dialog'); ?>
<?php endif; ?>
<?php
if (!$_getvar('suppressScripts')) :
foreach ($_getvar('jsLinks') as $jsLink) : ?>
    <script type="text/javascript" src="<?php
    echo $jsLink; ?>"></script>
<?php
endforeach; ?>

<script type="text/javascript">
    $(document).ready(function () {
        "use strict";

        sysPassApp.log.info("ready");
    });
</script>
<?php endif; ?>

</body> <!-- Close BODY...almost done..go..go..go -->
</html> <!-- Close HTML...ufff too much work!! :)) -->
<!-- Insert coin . . . -->
