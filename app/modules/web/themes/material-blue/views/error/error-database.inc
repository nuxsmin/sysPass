<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var TemplateInterface $this
 * @var callable $_getvar
 */
?>
<div id="actions" align="center">
    <?php
    include $this->includePartial('error-list'); ?>

    <div class="buttons">
        <button id="btnBack"
                type="button"
                class="btn-back mdl-button mdl-js-button sp-btn-secondary">
            <i class="material-icons"
               aria-hidden="true"><?php
                echo $icons->back()->getIcon(); ?></i>
            <?= htmlspecialchars(__('Back'), ENT_QUOTES) ?>
        </button>
        <?php if ($_getvar('isInstalled') === false): ?>
            <a class="mdl-button mdl-js-button sp-btn-primary"
               href="index.php?r=install">
                <?= htmlspecialchars(__('Install'), ENT_QUOTES) ?>
                <i class="material-icons" aria-hidden="true"><?= $icons->play()->getIcon() ?></i>
            </a>
        <?php endif; ?>
    </div>
</div>
