<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
/**
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Core\Exceptions\SPException;
use SP\Modules\Web\Mvc\View\TemplateInterface;

?>
<?php if (count($_getvar('errors')) > 0): ?>
    <ul class="errors round">
        <?php foreach ($_getvar('errors') as $err): ?>
            <?php if (is_array($err)): ?>
                <?php if ($err['type'] === SPException::CRITICAL): ?>
                    <li class="msg-critical">
                        <i class="material-icons <?php echo $icons->critical()->getClass(); ?>"><?php echo $icons->critical()->getIcon(); ?></i>
                        <strong><?php echo $err['description']; ?></strong>
                        <?php if ($err['hint']): ?>
                            <p class="hint">
                                <?php echo $err['hint']; ?>
                            </p>
                        <?php endif; ?>
                    </li>
                <?php elseif ($err['type'] === SPException::WARNING): ?>
                    <li class="msg-warning">
                        <i class="material-icons <?php echo $icons->warning()->getClass(); ?>"><?php echo $icons->warning()->getIcon(); ?></i>
                        <strong><?php echo $err['description']; ?></strong>
                        <?php if ($err['hint']): ?>
                            <p class="hint">
                                <?php echo $err['hint']; ?>
                            </p>
                        <?php endif; ?>
                    </li>
                <?php else: ?>
                    <li class="msg-ok">
                        <strong><?php echo $err['description']; ?></strong>
                        <?php if ($err['hint']): ?>
                            <i class="material-icons <?php echo $icons->info()->getClass(); ?>"><?php echo $icons->info()->getIcon(); ?></i>
                            <p class="hint">
                                <?php echo $err['hint']; ?>
                            </p>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
