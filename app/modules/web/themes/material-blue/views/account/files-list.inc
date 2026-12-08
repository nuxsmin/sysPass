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
 * @var \SP\Domain\Account\Models\File $file
 */
?>

<div id="files-wrap">
    <ul id="files-list" class="mdl-list sp-file-list">
        <?php
        foreach ($_getvar('files') as $file):
            $extension = mb_strtoupper((string)$file->getExtension());
            $rawName = (string)$file->getName();
            $escapedName = htmlspecialchars($rawName, ENT_QUOTES);
            $sizeBytes = max(0, (int)$file->getSize());

            if ($sizeBytes < 1024) {
                $formattedSize = sprintf('%d B', $sizeBytes);
            } elseif ($sizeBytes < 1048576) {
                $formattedSize = sprintf(
                    '%s KB',
                    rtrim(rtrim(number_format($sizeBytes / 1024, 1, '.', ''), '0'), '.')
                );
            } else {
                $formattedSize = sprintf(
                    '%s MB',
                    rtrim(rtrim(number_format($sizeBytes / 1048576, 1, '.', ''), '0'), '.')
                );
            }

            ?>
            <li class="mdl-list__item sp-file-row">
                <?php
                if ($file->getThumb() !== 'no_thumb' && !empty($file->getThumb())): ?>
                    <button type="button" class="btn-action sp-file-row__media"
                            title="<?php echo htmlspecialchars(__('View File'), ENT_QUOTES); ?>"
                            aria-label="<?php echo htmlspecialchars(sprintf('%s: %s', __('View File'), $rawName), ENT_QUOTES); ?>"
                            data-item-id="<?php echo $file->getId(); ?>"
                            data-action-route="<?php echo $_getvar('fileViewRoute'); ?>"
                            data-onclick="file/view">
                        <img class="sp-file-row__thumb"
                             src="data:image/png;base64,<?php
                             echo htmlspecialchars((string)$file->getThumb(), ENT_QUOTES); ?>"
                             alt=""/>
                    </button>
                <?php
                else: ?>
                    <span class="sp-file-row__media" aria-hidden="true">
                        <!-- Bootstrap Icons file-earmark; see docs/licenses/bootstrap-icons-MIT.txt. -->
                        <svg class="sp-file-row__icon bi bi-file-earmark" width="20" height="20" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true">
                            <path d="M14 4.5V14a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V2a2 2 0 0 1 2-2h5.5zm-3 0A1.5 1.5 0 0 1 9.5 3V1H4a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V4.5z"/>
                        </svg>
                    </span>
                <?php
                endif; ?>

                <span class="sp-file-row__info">
                    <span class="sp-file-row__name"
                          title="<?php
                          echo $escapedName; ?>"><?php
                        echo $escapedName; ?></span>
                    <span class="sp-file-row__size sp-tabular"><?php
                        echo $formattedSize; ?></span>
                </span>

                <span class="list-actions sp-file-row__actions">
                    <?php
                    if ($extension !== 'PDF'): ?>
                        <button type="button"
                                class="btn-action sp-file-row__action <?php
                                echo $icons->view()->getClass(); ?>"
                                title="<?php
                                echo htmlspecialchars(__('View File'), ENT_QUOTES); ?>"
                                aria-label="<?php
                                echo htmlspecialchars(sprintf('%s: %s', __('View File'), $rawName), ENT_QUOTES); ?>"
                                data-item-id="<?php
                                echo $file->getId(); ?>"
                                data-action-route="<?php
                                echo $_getvar('fileViewRoute'); ?>"
                                data-onclick="file/view">
                            <i class="material-icons" aria-hidden="true"><?php
                                echo $icons->view()->getIcon(); ?></i>
                        </button>
                    <?php
                    endif; ?>

                    <button type="button"
                            class="btn-action sp-file-row__action <?php
                            echo $icons->download()->getClass(); ?>"
                            title="<?php
                            echo htmlspecialchars(__('Download File'), ENT_QUOTES); ?>"
                            aria-label="<?php
                            echo htmlspecialchars(sprintf('%s: %s', __('Download File'), $rawName), ENT_QUOTES); ?>"
                            data-item-id="<?php
                            echo $file->getId(); ?>"
                            data-action-route="<?php
                            echo $_getvar('fileDownloadRoute'); ?>"
                            data-item-type="<?php
                            echo htmlspecialchars($extension, ENT_QUOTES); ?>"
                            data-onclick="file/download">
                        <i class="material-icons" aria-hidden="true"><?php
                            echo $icons->download()->getIcon(); ?></i>
                    </button>
                    <span class="mdl-typography--caption" role="status" aria-atomic="true" data-file-download-status></span>

                    <?php
                    if ($_getvar('deleteEnabled') === 1): ?>
                        <button type="button"
                                class="btn-action sp-file-row__action sp-file-row__action--danger <?php
                                echo $icons->delete()->getClass(); ?>"
                                title="<?php
                                echo htmlspecialchars(__('Delete File'), ENT_QUOTES); ?>"
                                aria-label="<?php
                                echo htmlspecialchars(sprintf('%s: %s', __('Delete File'), $rawName), ENT_QUOTES); ?>"
                                data-item-id="<?php
                                echo $file->getId(); ?>"
                                data-action-route="<?php
                                echo $_getvar('fileDeleteRoute'); ?>"
                                data-onclick="file/delete">
                            <i class="material-icons" aria-hidden="true"><?php
                                echo $icons->delete()->getIcon(); ?></i>
                        </button>
                    <?php
                    endif; ?>
                </span>
            </li>
        <?php
        endforeach; ?>
    </ul>
</div>
