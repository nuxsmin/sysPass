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

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var ConfigDataInterface $configData
 */
?>

<div id="data-linkedAccounts">
    <div class="data">
        <ul class="mdl-list">
            <?php
            foreach ($_getvar('linkedAccounts') as $account): ?>
                <li class="mdl-list__item">
                    <span class="btn-action mdl-list__item-primary-content">
                        <i class="material-icons mdl-list__item-icon">layers</i>
                        <?php
                        printf(
                            '%s (%s)',
                            htmlspecialchars($account->name, ENT_QUOTES),
                            htmlspecialchars($account->clientName, ENT_QUOTES)
                        ); ?>
                    </span>
                    <span class="list-actions">
                        <button type="button" class="btn-action sp-linked-account-action"
                                title="<?php echo htmlspecialchars(__('Edit Account'), ENT_QUOTES); ?>"
                                aria-label="<?php
                                echo htmlspecialchars(sprintf('%s: %s', __('Edit Account'), $account->name), ENT_QUOTES); ?>"
                                data-action-route="account/edit"
                                data-item-id="<?php echo $account->id; ?>"
                                data-onclick="account/edit">
                            <i class="material-icons <?php echo $icons->edit()->getClass(); ?>" aria-hidden="true"><?php
                                echo $icons->edit()->getIcon(); ?></i>
                        </button>

                        <button type="button" class="btn-action sp-linked-account-action"
                                title="<?php echo htmlspecialchars(__('Account Details'), ENT_QUOTES); ?>"
                                aria-label="<?php
                                echo htmlspecialchars(sprintf('%s: %s', __('Account Details'), $account->name), ENT_QUOTES); ?>"
                                data-action-route="account/view"
                                data-item-id="<?php echo $account->id; ?>"
                                data-onclick="account/view">
                            <i class="material-icons <?php echo $icons->view()->getClass(); ?>" aria-hidden="true"><?php
                                echo $icons->view()->getIcon(); ?></i>
                        </button>
                    </span>
                </li>
            <?php
            endforeach; ?>
        </ul>
    </div>
</div>
