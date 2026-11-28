<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
/**
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

?>
<div id="actions" align="center">
    <?php
    include $this->includePartial('error-list'); ?>

    <?php
    if (!$_getvar('skipBackButton')): ?>
        <div class="buttons">
            <button id="btnBack"
                    class="btn-back mdl-button mdl-js-button mdl-button--raised mdl-button--accent">
                <i class="material-icons"
                   title="<?php echo __('Back'); ?>"><?php echo $icons->back()->getIcon(); ?></i>
                <?php
                echo __('Back'); ?>
            </button>
        </div>
    <?php
    endif; ?>
</div>
