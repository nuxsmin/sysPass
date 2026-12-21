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


use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Common\Adapters\Date;
use SP\Domain\Common\Providers\Html;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionBase;
use SP\Modules\Web\Html\DataGrid\DataGridTab;

use function SP\__;
use function SP\mb_ucfirst;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var ConfigDataInterface $configData
 * @var AccountSearchItem $account
 * @var DataGridTab $data
 * @var DataGridActionBase $actionMenu
 * @var DataGridActionBase $action
 * @var AccountSearchItem $accountSearchItem
 */

if (!isset($data)) {
    $data = $_getvar('data');
}

$wikiFilter = $_getvar('wikiFilter');
$favoriteRouteOn = $_getvar('favoriteRouteOn');
$favoriteRouteOff = $_getvar('favoriteRouteOff');
?>

<div id="data-search">
    <?php
    foreach ($data->getData()->getData() as $index => $accountSearchItem):
        if ($index === 'count'): continue; endif;
        $accountSearchData = $accountSearchItem->getAccountSearchView();
        $clientInitial = htmlspecialchars(mb_ucfirst($accountSearchData->getClientName() ?? ''), ENT_QUOTES);
        ?>

        <div class="account-label">
            <div class="label-left">
                <div class="label-row-up">
                    <div class="field-customer label-field">
                        <div class="field-name-hidden"><?php
                            echo __('Client'); ?></div>
                        <?php
                        if (null !== $accountSearchItem->getClientLink()): ?>
                            <a href="<?php
                            echo htmlspecialchars($accountSearchItem->getClientLink(), ENT_QUOTES); ?>"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="sp-client-link"
                               title="<?php
                               echo htmlspecialchars(__('Search in Wiki'), ENT_QUOTES); ?>">
                                <span class="sp-client-identity">
                                    <span style="background-color: <?php
                                    echo $accountSearchItem->getColor(); ?>;"
                                          class="mdl-chip__contact mdl-color-text--white"
                                          aria-hidden="true">
                                        <?php
                                        echo $clientInitial; ?>
                                    </span>
                                    <span class="sp-client-name"
                                          title="<?php
                                          echo htmlspecialchars($accountSearchData->getClientName(), ENT_QUOTES); ?>">
                                        <?php
                                        echo htmlspecialchars($accountSearchItem->getShortClientName(), ENT_QUOTES); ?>
                                    </span>
                                </span>
                            </a>
                        <?php
                        else: ?>
                            <span class="sp-client-identity">
                                <span style="background-color: <?php
                                echo $accountSearchItem->getColor(); ?>;"
                                      class="mdl-chip__contact mdl-color-text--white"
                                      aria-hidden="true">
                                    <?php
                                    echo $clientInitial; ?>
                                </span>
                                <span class="sp-client-name"
                                      title="<?php
                                      echo htmlspecialchars($accountSearchData->getClientName(), ENT_QUOTES); ?>">
                                    <?php
                                    echo htmlspecialchars($accountSearchItem->getShortClientName(), ENT_QUOTES); ?>
                                </span>
                            </span>
                        <?php
                        endif; ?>
                    </div>

                    <div class="field-account field-text label-field">
                        <div class="field-name"><?php
                            echo __('Name'); ?></div>
                        <div class="sp-account-name-wrap">
                            <?php
                            if ($accountSearchItem->isShow()
                                && $accountSearchItem::$accountLink
                                && $accountSearchItem->getLink()
                            ): ?>
                                <button type="button"
                                        title="<?php
                                        echo htmlspecialchars(__('Account Details'), ENT_QUOTES); ?>"
                                        class="btn-action sp-account-title"
                                        data-action-route="<?php
                                        echo htmlspecialchars((string)$_getvar('viewAccountRoute'), ENT_QUOTES); ?>"
                                        data-item-id="<?php
                                        echo $accountSearchData->getId(); ?>"
                                        data-onclick="account/view"><?php
                                    echo htmlspecialchars($accountSearchData->getName(), ENT_QUOTES); ?></button>
                            <?php
                            else: ?>
                                <div class="field-text sp-account-title">
                                    <?php
                                    echo htmlspecialchars($accountSearchData->getName(), ENT_QUOTES); ?>
                                </div>
                            <?php
                            endif; ?>
                        </div>
                        <?php if ($accountSearchItem->isShow() && $accountSearchItem->getTags() !== []): ?>
                            <div class="tags-box">
                                <?php
                                foreach ($accountSearchItem->getTags() as $tag): ?>
                                    <button type="button"
                                            class="tag sp-tag-chip"
                                            title="<?php
                                            echo htmlspecialchars(
                                                sprintf(__('Filter by tag: %s'), $tag->name),
                                                ENT_QUOTES
                                            ); ?>"
                                            data-tag-id="<?php
                                            echo $tag->id; ?>">
                                        <?php
                                        echo htmlspecialchars($tag->name, ENT_QUOTES); ?>
                                    </button>
                                <?php
                                endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="field-category field-text label-field">
                        <div class="field-name"><?php
                            echo __('Category'); ?></div>
                        <div class="field-text">
                            <?php
                            echo htmlspecialchars($accountSearchData->getCategoryName(), ENT_QUOTES); ?>
                        </div>
                    </div>

                    <?php
                    if ($accountSearchItem->isShow()): ?>
                        <div class="field-user field-text label-field">
                            <div class="field-name"><?php
                                echo __('User'); ?></div>
                            <div class="field-text">
                                <?php
                                echo htmlspecialchars($accountSearchItem->getShortLogin(), ENT_QUOTES); ?>
                            </div>
                        </div>

                        <div class="field-url field-text label-field">
                            <div class="field-name"><?php
                                echo __('URL / IP'); ?></div>
                            <?php
                            if ($accountSearchItem->isUrlIslink()): ?>
                                <a href="<?php
                                echo $accountSearchItem->getSafeUrl(); ?>"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   title="<?php
                                   printf(
                                       __('Open link to: %s'),
                                       htmlspecialchars($accountSearchData->getUrl(), ENT_QUOTES)
                                   ); ?>">
                                    <?php
                                    echo htmlspecialchars($accountSearchItem->getShortUrl(), ENT_QUOTES); ?>
                                </a>
                            <?php
                            else: ?>
                                <div class="field-text"><?php
                                    echo htmlspecialchars(
                                        $accountSearchItem->getShortUrl(),
                                        ENT_QUOTES
                                    ); ?></div>
                            <?php
                            endif; ?>
                        </div>
                    <?php
                    else: ?>
                        <div class="field-user field-text label-field"></div>
                        <div class="field-url field-text label-field"></div>
                    <?php
                    endif; ?>
                </div>
            </div>
            <div class="label-right">
                <div class="account-info">
                    <?php
                    if ($accountSearchItem->isShow()): ?>
                        <?php
                        if ($accountSearchItem->isPasswordExpired()): ?>
                            <span id="icon-expired-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-status-badge sp-status-badge--warning">
                                <i class="material-icons <?php
                                echo $icons->warning()->getClass(); ?>" aria-hidden="true">
                                    <?php
                                    echo $icons->warning()->getIcon(); ?></i>
                                <span><?php echo __('Expired'); ?></span>
                            </span>
                            <span
                                    for="icon-expired-<?php
                                    echo $accountSearchData->getId(); ?>"
                                    class="mdl-tooltip mdl-tooltip--top">
                                <?php
                                echo __('Password Expired'); ?>
                            </span>
                        <?php
                        endif; ?>

                        <?php
                        if ($accountSearchData->getIsPrivate() === 1): ?>
                            <span id="icon-private-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-item sp-prop-item--muted">
                                <i class="material-icons" aria-hidden="true">lock</i>
                                <span><?php echo __('Private'); ?></span>
                            </span>
                            <span
                                    for="icon-private-<?php
                                    echo $accountSearchData->getId(); ?>"
                                    class="mdl-tooltip mdl-tooltip--top">
                                <?php
                                echo __('Private Account'); ?>
                            </span>
                        <?php
                        elseif ($accountSearchData->getIsPrivateGroup() === 1): ?>
                            <span id="icon-private-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-item sp-prop-item--muted">
                                <i class="material-icons" aria-hidden="true">lock_open</i>
                                <span><?php echo __('Private (Group)'); ?></span>
                            </span>
                            <span
                                    for="icon-private-<?php
                                    echo $accountSearchData->getId(); ?>"
                                    class="mdl-tooltip mdl-tooltip--top">
                                <?php
                                echo __('Private Account (Group)'); ?>
                            </span>
                        <?php
                        else: ?>
                            <span id="accesses-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-item sp-prop-item--info">
                                <i class="material-icons" aria-hidden="true">face</i>
                                <span><?php echo __('Shared'); ?></span>
                            </span>

                            <div class="mdl-tooltip mdl-tooltip--top"
                                 for="accesses-<?php
                                 echo $accountSearchData->getId(); ?>">
                                <div class="tooltip-text">
                                    <p class="tooltip-header"><?php
                                        echo __('Permissions'); ?></p>
                                    <p>
                                        <?php
                                        echo implode('<br>', $accountSearchItem->getAccesses()); ?>
                                    </p>
                                </div>
                            </div>
                        <?php
                        endif; ?>

                        <?php
                        if ($accountSearchData->getNotes() !== ''): ?>
                            <span id="notes-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-icon">
                                <i class="material-icons" aria-hidden="true">speaker_notes</i>
                            </span>
                            <div class="mdl-tooltip mdl-tooltip--top"
                                 for="notes-<?php
                                 echo $accountSearchData->getId(); ?>">
                                <div class="tooltip-text">
                                    <p class="tooltip-header"><?php
                                        echo __('Notes'); ?></p>
                                    <p>
                                        <?php
                                        echo nl2br(htmlspecialchars($accountSearchItem->getShortNotes(), ENT_QUOTES)); ?>
                                    </p>
                                </div>
                            </div>
                        <?php
                        endif; ?>

                        <?php
                        if ($accountSearchItem->getNumFiles() > 0): ?>
                            <span id="attachments-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-icon">
                                <i class="material-icons" aria-hidden="true">attach_file</i>
                                <span class="sp-prop-count sp-tabular"><?php
                                    echo $accountSearchItem->getNumFiles(); ?></span>
                            </span>
                            <div class="mdl-tooltip mdl-tooltip--top"
                                 for="attachments-<?php
                                 echo $accountSearchData->getId(); ?>">
                                <div class="tooltip-text">
                                    <?php
                                    printf(
                                        '%s: %d',
                                        __('Attachments'),
                                        $accountSearchItem->getNumFiles()
                                    ); ?>
                                </div>
                            </div>
                        <?php
                        endif; ?>

                        <?php
                        if (null !== $accountSearchItem->getPublicLink()): ?>
                            <span id="publiclink-<?php
                            echo $accountSearchData->getId(); ?>"
                                  class="sp-prop-icon">
                                <i class="material-icons" aria-hidden="true"><?php
                                    echo $icons->publicLink()->getIcon(); ?></i>
                            </span>
                            <div class="mdl-tooltip mdl-tooltip--top"
                                 for="publiclink-<?php
                                 echo $accountSearchData->getId(); ?>">
                                <div class="tooltip-text">
                                    <p class="tooltip-header"><?php
                                        echo __('Public Link'); ?></p>
                                    <p>
                                        <?php
                                        printf(
                                            '%s: %s',
                                            __('Expiry Date'),
                                            Date::getDateFromUnix($accountSearchData->getPublicLinkDateExpire())
                                        ); ?>
                                        <br>
                                        <?php
                                        printf(
                                            '%s: %s',
                                            __('Visits'),
                                            $accountSearchData->getPublicLinkTotalCountViews()
                                        ); ?>
                                    </p>
                                </div>
                            </div>
                        <?php
                        endif; ?>

                        <?php
                        if ($wikiFilter
                            && $accountSearchItem->isWikiMatch($wikiFilter)
                        ): ?>
                            <a href="<?php
                            echo htmlspecialchars(
                                Html::getSafeUrl(
                                    $_getvar('wikiPageUrl') . urlencode((string)$accountSearchData->getName())
                                ),
                                ENT_QUOTES
                            ); ?>"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="sp-prop-link"
                               aria-label="<?php echo htmlspecialchars(__('Link to Wiki'), ENT_QUOTES); ?>"
                               title="<?php
                               echo htmlspecialchars(__('Link to Wiki'), ENT_QUOTES); ?>">
                                <i class="material-icons" aria-hidden="true">library_books</i>
                            </a>
                        <?php
                        endif; ?>

                        <?php
                        $isFavorite = $accountSearchItem->isFavorite();
                        $favoriteLabel = $isFavorite ? __('Delete Favorite') : __('Mark as Favorite');
                        ?>
                        <button type="button"
                                id="btn-favorite-<?php
                                echo $accountSearchData->getId(); ?>"
                                class="icon-favorite sp-fav-btn"
                                aria-pressed="<?php echo $isFavorite ? 'true' : 'false'; ?>"
                                aria-label="<?php echo htmlspecialchars($favoriteLabel, ENT_QUOTES); ?>"
                                data-action-route-on="<?php
                                echo $favoriteRouteOn; ?>"
                                data-action-route-off="<?php
                                echo $favoriteRouteOff; ?>"
                                data-item-id="<?php
                                echo $accountSearchData->getId(); ?>"
                                data-status="<?php
                                echo $isFavorite ? 'on' : 'off'; ?>">
                            <i class="material-icons<?php echo $isFavorite ? ' sp-color-text--warning' : ''; ?>"
                               aria-hidden="true"><?php echo $isFavorite ? 'star' : 'star_border'; ?></i>
                        </button>
                        <span
                                for="btn-favorite-<?php
                                echo $accountSearchData->getId(); ?>"
                                class="mdl-tooltip mdl-tooltip--top">
                            <?php echo htmlspecialchars($favoriteLabel, ENT_QUOTES); ?>
                        </span>
                    <?php
                    endif; ?>
                </div>


                <?php
                if ($accountSearchItem->isShow()
                    || $accountSearchItem->isShowRequest()
                ): ?>
                    <div class="account-actions">
                        <?php
                        foreach ($data->getDataActionsFiltered($accountSearchItem) as $action):
                            $actionUid = uniqid('btn-action-', true);
                            $actionLabel = htmlspecialchars((string)$action->getTitle(), ENT_QUOTES);
                            ?>
                            <button type="button"
                                    id="<?php echo $actionUid; ?>"
                                    class="btn-action sp-row-action-btn <?php
                                    echo $action->getClassesAsString(); ?>"
                                    aria-label="<?php echo $actionLabel; ?>"
                                    data-item-id="<?php
                                    echo $accountSearchData->getId(); ?>"
                                    data-parent-id="<?php
                                    echo $accountSearchItem->isShow() ? (int)$accountSearchData->getParentId() : 0; ?>"
                                <?php
                                foreach ($action->getData() as $dataName => $dataValue):
                                    printf(
                                        'data-%s="%s"',
                                        htmlspecialchars((string)$dataName, ENT_QUOTES),
                                        htmlspecialchars((string)$dataValue, ENT_QUOTES)
                                    );
                                endforeach; ?>>
                                <i class="material-icons <?php
                                echo $action->getIcon()->getClass(); ?>"
                                   aria-hidden="true"><?php
                                    echo $action->getIcon()->getIcon(); ?></i>
                            </button>
                            <span
                                    for="<?php
                                    echo $actionUid; ?>"
                                    class="mdl-tooltip mdl-tooltip--bottom"><?php
                                echo $actionLabel; ?></span>
                        <?php
                        endforeach; ?>

                        <?php
                        if ($data->getDataActionsMenuCount()):
                            $actionsMenu = $data->getDataActionsMenuFiltered($accountSearchItem);
                            if (count($actionsMenu) > 0):
                                $actionMenuUid = uniqid('actions-menu-lower-right-', true);
                                ?>
                                <button type="button"
                                        id="<?php
                                        echo $actionMenuUid; ?>"
                                        aria-label="<?php echo htmlspecialchars(__('More Actions'), ENT_QUOTES); ?>"
                                        class="mdl-button mdl-js-button mdl-button--icon">
                                    <i class="material-icons" aria-hidden="true">more_vert</i>
                                </button>
                                <ul class="mdl-menu mdl-menu--bottom-right mdl-js-menu mdl-js-ripple-effect"
                                    for="<?php
                                    echo $actionMenuUid; ?>">

                                    <?php
                                    foreach ($actionsMenu as $actionMenu): ?>
                                        <li class="btn-action mdl-menu__item <?php
                                        echo $actionMenu->getClassesAsString(); ?>"
                                            data-item-id="<?php
                                            echo $accountSearchData->getId(); ?>"
                                            data-parent-id="<?php
                                            echo $accountSearchItem->isShow() ? (int)$accountSearchData->getParentId() : 0; ?>"
                                            <?php
                                            foreach ($actionMenu->getData() as $dataName => $dataValue):
                                                printf(
                                                    'data-%s="%s"',
                                                    htmlspecialchars((string)$dataName, ENT_QUOTES),
                                                    htmlspecialchars((string)$dataValue, ENT_QUOTES)
                                                );
                                            endforeach; ?>>
                                            <i class="material-icons <?php
                                            echo $actionMenu->getIcon()->getClass(); ?>"
                                               aria-hidden="true">
                                                <?php
                                                echo $actionMenu->getIcon()->getIcon(); ?>
                                            </i>
                                            <?php
                                            echo htmlspecialchars((string)$actionMenu->getName(), ENT_QUOTES); ?>
                                        </li>
                                    <?php
                                    endforeach; ?>
                                </ul>
                            <?php
                            endif; ?>
                        <?php
                        endif; ?>
                    </div>
                <?php
                endif; ?>
            </div>
        </div>
    <?php
    endforeach; ?>
</div>
