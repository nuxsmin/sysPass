<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
/**
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

?>
<?php if ($_getvar('accessDeniedPage')): ?>
    <style>
        .sp-access-denied { box-sizing: border-box; max-width: 32rem; margin: 32px auto; padding: 24px; text-align: left; color: var(--sp-text); background: var(--sp-surface); border-radius: 10px; }
        .sp-access-denied h1 { margin: 0 0 16px; font-size: 24px; line-height: 1.35; }
        .sp-access-denied p { font-size: 16px; line-height: 1.5; }
        .sp-access-denied a { text-transform: none; }
        .sp-access-denied a:focus-visible { outline: 2px solid var(--sp-focus); outline-offset: 3px; }
        @media (max-width: 560px) { .sp-access-denied { margin: 24px 16px; } }
    </style>
    <div id="actions">
        <section class="sp-access-denied" aria-labelledby="access-denied-title">
            <div role="alert">
                <h1 id="access-denied-title"><?php echo __('Access denied'); ?></h1>
                <p><?php echo __('You don\'t have permission to access this page. Contact your administrator if you believe you should have access.'); ?></p>
            </div>
            <?php if (!$_getvar('skipBackButton')): ?>
                <a id="access-denied-back" href="index.php" class="mdl-button mdl-js-button sp-btn-secondary"><?php echo __('Back'); ?></a>
                <script>
                    document.getElementById('access-denied-back').addEventListener('click', function (event) {
                        if (typeof sysPassApp !== 'undefined' && sysPassApp.requests &&
                            sysPassApp.requests.history.length() > 0) {
                            const history = sysPassApp.requests.history.get();
                            const previousAction = history[history.length - 1];
                            if (previousAction) {
                                event.preventDefault();
                                if (!previousAction.omitActionToken) {
                                    previousAction.data = previousAction.data || {};
                                    previousAction.data.sk = sysPassApp.sk.get();
                                }
                                sysPassApp.requests.getActionCall(previousAction, previousAction.callback);
                                return;
                            }
                        }
                        if (!document.referrer || window.history.length < 2) return;
                        try {
                            const previous = new URL(document.referrer);
                            if (previous.origin === window.location.origin && previous.href !== window.location.href) {
                                event.preventDefault();
                                window.history.back();
                            }
                        } catch (error) {
                            // Follow the home link when the referrer is not a usable URL.
                        }
                    });
                </script>
            <?php endif; ?>
        </section>
    </div>
<?php else: ?>
<div id="actions" align="center">
    <?php
    include $this->includePartial('error-list'); ?>

    <?php
    if (!$_getvar('skipBackButton')): ?>
        <div class="buttons">
            <button id="btnBack" type="button"
                    class="btn-back mdl-button mdl-js-button sp-btn-secondary">
                <i class="material-icons" aria-hidden="true"><?php echo $icons->back()->getIcon(); ?></i>
                <?php
                echo __('Back'); ?>
            </button>
        </div>
    <?php
    endif; ?>
</div>
<?php endif; ?>
