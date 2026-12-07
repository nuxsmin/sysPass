<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/** @var callable $_getvar */
/** @var TemplateInterface $this */
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div id="box-pub-noheader">
    <?php include $this->includePartial('auth-brand'); ?>
    <main id="box-login" class="box-form sp-panel round" aria-labelledby="reset-title">
        <h1 id="reset-title" class="sp-auth-title"
            data-confirmation="<?= $escape(__('Request submitted')) ?>"><?= $escape(__('Reset password')) ?></h1>
        <p id="reset-feedback" class="sp-reset-feedback" role="status" tabindex="-1"></p>
        <p id="reset-confirmation" class="sp-reset-feedback" hidden><?= $escape(__('If the provided details match an eligible account, password reset instructions will be sent to the associated email address.')) ?></p>
        <form id="frmPassReset" action="index.php?r=userPassReset/saveRequest" method="post" class="form-action"
              data-onsubmit="user/requestPasswordReset" data-action-route="userPassReset/saveRequest"
              data-pending="<?= $escape(__('Requesting password reset…')) ?>"
              data-failure="<?= $escape(__('The request could not be completed. Please try again.')) ?>"
              aria-describedby="reset-intro" novalidate>
            <p id="reset-intro"><?= $escape(__('Enter your username and email address to request a password reset.')) ?></p>
            <fieldset id="box-data">
                <div class="form-control">
                    <div class="mdl-textfield mdl-js-textfield">
                        <label class="mdl-textfield__label" for="login"><?= $escape(__('User')) ?></label>
                        <input id="login" name="login" type="text" required class="mdl-textfield__input"
                               autocomplete="username" aria-describedby="reset-login-error">
                    </div>
                    <p id="reset-login-error" class="sp-reset-field-error" hidden><?= $escape(__('Enter your username.')) ?></p>
                </div>
                <div class="form-control">
                    <div class="mdl-textfield mdl-js-textfield">
                        <label class="mdl-textfield__label" for="email"><?= $escape(__('Email address')) ?></label>
                        <input id="email" name="email" type="email" required class="mdl-textfield__input"
                               autocomplete="email" aria-describedby="reset-email-error">
                    </div>
                    <p id="reset-email-error" class="sp-reset-field-error" hidden><?= $escape(__('Enter a valid email address.')) ?></p>
                </div>
                <input type="hidden" name="isAjax" value="1">
            </fieldset>
            <div class="sp-auth-actions">
                <button id="btnRequest" type="submit"
                        class="mdl-button mdl-js-button mdl-js-ripple-effect mdl-button--colored sp-btn-primary sp-auth-primary">
                    <?= $escape(__('Request password reset')) ?>
                </button>
            </div>
        </form>
        <div id="box-actions">
            <a href="index.php"><?= $escape(__('Back to sign in')) ?></a>
        </div>
        <div id="reset-confirmation-actions" class="sp-auth-actions" hidden>
            <a class="mdl-button sp-btn-primary sp-auth-primary" href="index.php"><?= $escape(__('Back to sign in')) ?></a>
        </div>
    </main>
</div>
