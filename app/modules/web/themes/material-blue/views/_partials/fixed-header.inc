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

/**
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Modules\Web\Html\Assets\IconInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

?>
<div class="mdl-layout mdl-js-layout mdl-layout--fixed-header mdl-layout--no-desktop-drawer-button">
    <header class="mdl-layout__header sp-header-primary">
        <div class="mdl-layout__header-row">
            <!-- Title -->
            <span class="mdl-layout-icon sp-header-brand">
                <button type="button"
                        class="sp-brand-home btn-menu"
                        aria-label="<?php echo htmlspecialchars(__('sysPass home'), ENT_QUOTES); ?>"
                        data-route="<?php echo $_getvar('homeRoute'); ?>"
                        data-view="search"
                        data-historyReset="1">
                    <img class="logo sp-brand-logo--wide"
                         src="<?php echo $_getvar('logo_horizontal_reversed'); ?>"
                         alt=""
                         aria-hidden="true"/>
                    <img class="logo sp-brand-logo--compact"
                         src="<?php echo $_getvar('logo_symbol_reversed'); ?>"
                         alt=""
                         aria-hidden="true"/>
                </button>
            </span>

            <?php if ($_getvar('useMenu') && $_getvar('loggedIn')): ?>
                <!-- Add spacer, to align navigation to the right -->
                <div class="mdl-layout-spacer"></div>
                <!-- Navigation -->
                <nav class="mdl-navigation mdl-layout--large-screen-only">
                    <?php /** @var DataGridAction $action */
                    foreach ($_getvar('actions') as $action): ?>
                        <button type="button" id="btn-<?php echo $action->getId(); ?>"
                           class="btn-menu mdl-navigation__link"
                           aria-label="<?php echo htmlspecialchars($action->getTitle(), ENT_QUOTES); ?>"
                            <?php foreach ($action->getData() as $dataName => $dataValue): ?>
                                <?php echo 'data-', $dataName, '="', $dataValue, '"'; ?>
                            <?php endforeach; ?>>
                            <i class="material-icons"><?php echo $action->getIcon()->getIcon(); ?></i>
                        </button>
                        <span for="btn-<?php echo $action->getId(); ?>"
                              class="mdl-tooltip mdl-tooltip--bottom"><?php echo $action->getTitle(); ?></span>
                    <?php endforeach; ?>

                    <button type="button" id="notifications" class="btn-menu mdl-navigation__link"
                       aria-label="<?php echo htmlspecialchars(__('Notifications'), ENT_QUOTES); ?>"
                       data-route="notification/index"
                       data-historyreset="1"
                       data-view="notifications">
                        <i class="material-icons mdl-badge mdl-badge--overlap notifications-badge"
                           data-badge="0"
                           data-color-class="sp-color-text--warning">notifications</i>
                    </button>

                    <span for="notifications"
                          class="mdl-tooltip mdl-tooltip--bottom notifications-tooltip">
                    </span>

                    <!-- User's menu -->
                    <!-- Right aligned menu below button -->
                    <button id="users-menu-lower-right"
                            aria-label="<?php echo htmlspecialchars(__('User menu'), ENT_QUOTES); ?>"
                            class="mdl-button mdl-js-button mdl-button--icon">
                        <i class="material-icons">more_vert</i>
                    </button>

                    <ul class="mdl-menu mdl-menu--bottom-right mdl-js-menu mdl-js-ripple-effect"
                        for="users-menu-lower-right">
                        <?php if ($_getvar('showPassIcon')): ?>
                            <li id="btnUserPass"
                                class="btn-action mdl-menu__item"
                                data-onclick="appMgmt/show"
                                data-action-route="user/editPass"
                                data-item-id="<?php echo $_getvar('ctx_userId'); ?>">
                                <i class="material-icons">lock</i>
                                <?php echo __('Change User\'s Password'); ?>
                            </li>
                        <?php endif; ?>
                        <li id="btnPrefs" class="btn-action mdl-menu__item"
                            data-onclick="user/showSettings"
                            data-action-route="userSettingsManager/index">
                            <i class="material-icons">account_circle</i>
                            <?php echo __('User preferences'); ?>
                        </li>
                        <li class="mdl-menu__item--full-bleed-divider"></li>
                        <li class="btn-action mdl-menu__item"
                            title="<?php echo __('Sign Out'); ?>"
                            data-onclick="main/logout">
                            <i class="material-icons">exit_to_app</i>
                            <?php echo __('Sign Out'); ?>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($_getvar('useMenu') && $_getvar('loggedIn')): ?>
        <div class="mdl-layout__drawer">
            <span class="mdl-layout-title"><?php echo $_getvar('app_name'); ?></span>
            <nav class="mdl-navigation">
                <?php /** @var DataGridAction $action */
                foreach ($_getvar('actions') as $action): ?>
                    <a id="btn-drawer-<?php echo $action->getId(); ?>"
                       class="btn-menu mdl-navigation__link"
                        <?php foreach ($action->getData() as $dataName => $dataValue): ?>
                            <?php echo 'data-', $dataName, '="', $dataValue, '"'; ?>
                        <?php endforeach; ?>>
                        <i class="material-icons"><?php echo $action->getIcon()->getIcon(); ?></i>
                        <?php echo $action->getTitle(); ?>
                    </a>
                <?php endforeach; ?>

                <a id="notifications-drawer"
                   class="btn-menu mdl-navigation__link"
                   data-route="notification/index"
                   data-historyreset="1"
                   data-view="notifications">
                    <i class="material-icons mdl-badge mdl-badge--overlap notifications-badge"
                       data-badge="0"
                       data-color-class="sp-color-text--warning">notifications</i>
                    <?php echo __('Notifications'); ?>
                </a>

                <span for="notifications-drawer"
                      class="mdl-tooltip mdl-tooltip--bottom notifications-tooltip">
                </span>

                <span class="mdl-menu__item--full-bleed-divider"></span>

                <?php if ($_getvar('showPassIcon')): ?>
                    <a class="btn-action mdl-navigation__link"
                       title="<?php echo __('Change User\'s Password'); ?>"
                       data-onclick="appMgmt/show"
                       data-action-route="user/editPass"
                       data-item-id="<?php echo $_getvar('ctx_userId'); ?>">
                        <i class="btn-action material-icons">security</i>
                        <?php echo __('Change User\'s Password'); ?>
                    </a>
                <?php endif; ?>

                <a class="btn-action mdl-navigation__link"
                   title="<?php echo __('User preferences'); ?>"
                   data-onclick="user/showSettings"
                   data-action-route="userSettingsManager/index">
                    <i class="btn-action material-icons">account_circle</i>
                    <span id="user-name"><?php echo $_getvar('ctx_userName'); ?></span>
                    <span for="user-name"
                          class="mdl-tooltip mdl-tooltip--top"><?php printf('%s : %s', __('Group'), $_getvar('ctx_userGroup')); ?></span>
                    <?php
                    /** @var IconInterface $ctx_userType */
                    $ctx_userType = $_getvar('ctx_userType');

                    if ($ctx_userType): ?>
                        <i id="user-type"
                           class="material-icons"><?php echo $ctx_userType->getIcon(); ?></i>
                        <span for="user-type"
                              class="mdl-tooltip mdl-tooltip--top"><?php echo $ctx_userType->getTitle(); ?></span>
                    <?php endif; ?>
                </a>

                <span class="mdl-menu__item--full-bleed-divider"></span>

                <a class="btn-action mdl-navigation__link"
                   title="<?php echo __('Sign Out'); ?>"
                   data-onclick="main/logout">
                    <i class="material-icons">exit_to_app</i>
                    <?php echo __('Sign Out'); ?>
                </a>

                <span class="mdl-menu__item--full-bleed-divider"></span>

                <a class="mdl-navigation__link" href="#">
                    <?php
                    if ($_getvar('httpsEnabled')) : ?>
                        <i class="material-icons sp-color-text--success" aria-hidden="true">lock</i><span>HTTPS</span>
                    <?php
                    else : ?>
                        <i class="material-icons sp-color-text--error" aria-hidden="true">lock_open</i><span>HTTP</span>
                    <?php endif; ?>

                    <?php
                    if ($_getvar('isDemo')) : ?>
                        <span class="status-info"><?php echo __('Demo'); ?></span>
                    <?php endif; ?>

                    <?php echo $_getvar('app_name'), ' ', $_getvar('app_version'); ?>
                </a>
            </nav>
        </div>
    <?php endif; ?>

    <main class="mdl-layout__content">
        <?php if ($_getvar('signedInWithRecoveryCode')): ?>
            <p role="status">
                <?= __('You signed in with a recovery code. Replace your authenticator or regenerate your recovery codes.') ?>
                <a href="index.php?r=login/recovery"><?= __('Manage authenticator recovery') ?></a>
            </p>
        <?php endif; ?>
        <div id="content"
             data-page="<?php echo $_getvar('contentPage', ''); ?>">
            <?php
            foreach ($this->getContentTemplates() as $template) :
                include $template;
            endforeach;
            ?>
        </div>
    </main>
</div> <!-- Close mdl-layout -->
