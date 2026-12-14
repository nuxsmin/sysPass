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


use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionInterface;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var AccountView $accountView
 * @var AccountPermission $accountAcl
 * @var ConfigDataInterface $configData
 */
?>

<div class="item-actions">
    <ul>
        <?php
        /** @var DataGridActionInterface $action */
        foreach ($_getvar('accountActions') as $action): ?>
            <li>
                <button id="<?php
                echo $action->getId(); ?>"
                        class="mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?php
                        echo $action->getClassesAsString(), ' ', $action->getIcon()->getClassButton(); ?>"
                    <?php
                    foreach (
                        $action->getData() as $key => $value
                    ): echo ' data-', $key, '="', $value, '"'; endforeach; ?>
                    <?php
                    foreach ($action->getAttributes() as $key => $value): echo ' ' .
                                                                               $key, '="', $value, '"'; endforeach; ?>
                        title="<?php
                        echo $action->getTitle(); ?>">
                    <i class="material-icons"><?php
                        echo $action->getIcon()->getIcon(); ?></i>
                </button>
            </li>
        <?php
        endforeach; ?>
    </ul>
    <?php
    $accountActionsMenu = $_getvar('accountActionsMenu');
    if ($accountActionsMenu && count($accountActionsMenu) > 0): ?>
        <div>
            <button type="button" id="actions-menu-account"
                    aria-label="<?= htmlspecialchars(__('More Actions'), ENT_QUOTES) ?>"
                    class="mdl-button mdl-js-button mdl-button--icon">
                <i class="material-icons" aria-hidden="true">more_vert</i>
            </button>
            <ul class="mdl-menu mdl-menu--top-right mdl-js-menu mdl-js-ripple-effect"
                for="actions-menu-account">
                <?php
                foreach ($accountActionsMenu as $action): ?>
                    <li class="mdl-menu__item btn-action <?php
                    echo $action->getClassesAsString(); ?>"
                        id="<?php
                        echo $action->getId(); ?>"
                        <?php
                        foreach (
                            $action->getData() as $key => $value
                        ): echo ' data-', $key, '="', $value, '"'; endforeach; ?>
                        <?php
                        foreach (
                            $action->getAttributes() as $key => $value
                        ): echo ' ' . $key, '="', $value, '"'; endforeach; ?>
                        title="<?php
                        echo $action->getTitle(); ?>">
                        <i class="material-icons <?php
                        echo $action->getIcon()->getClass(); ?>"><?php
                            echo $action->getIcon()->getIcon(); ?></i>
                        <?php
                        echo $action->getName(); ?>
                    </li>
                <?php
                endforeach; ?>
            </ul>
        </div>
    <?php
    endif; ?>
</div>
