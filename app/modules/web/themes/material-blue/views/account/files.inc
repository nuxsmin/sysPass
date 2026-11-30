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

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var AccountView $accountView
 * @var AccountPermission $accountAcl
 * @var ConfigDataInterface $configData
 */
?>

<div id="data-files">
    <div class="data">
        <div id="list-account-files"
             data-action-route="<?php
             echo $_getvar('fileListRoute'); ?>"
             data-item-id="<?php
             echo $_getvar('accountId'); ?>"
             data-history="<?php
             echo $_getvar('accountIsHistory', false); ?>"
             data-delete="<?php
             echo (int)$accountAcl->isShowDelete(); ?>">
        </div>

        <?php
        if ($_getvar('editAction') && $_getvar('fileUploadEnabled', false) && $accountAcl->isResultEdit()): ?>
            <div id="box-upload-files">
                <div id="drop-account-files"
                     class="round dropzone sp-file-dropzone"
                     role="button"
                     tabindex="0"
                     aria-labelledby="drop-account-files-label"
                     aria-describedby="drop-account-files-hint"
                     data-files-ext="<?php
                     echo $_getvar('filesAllowedExts'); ?>"
                     data-item-id="<?php
                     echo $_getvar('accountId'); ?>"
                     data-action-route="<?php
                     echo $_getvar('fileUploadRoute'); ?>"
                     data-delete="<?php
                     echo (int)$accountAcl->isShowDelete(); ?>">
                    <i class="material-icons sp-file-dropzone__icon" aria-hidden="true">cloud_upload</i>
                    <span id="drop-account-files-label" class="sp-file-dropzone__title"><?php
                        echo __('Drop files here (max. 5) or click to select'); ?></span>
                    <span id="drop-account-files-hint" class="sp-file-dropzone__hint sp-tabular"><?php
                        printf(__('Maximum file size: %d MB'), $_getvar('maxFileSize')); ?></span>
                </div>
                <span class="sp-file-dropzone__status sp-file-upload-status"
                      role="status"
                      aria-live="polite"
                      data-uploading-text="<?php
                      echo htmlspecialchars(__('Please, wait while the process is running'), ENT_QUOTES); ?>"
                      hidden></span>
                <form method="post" enctype="multipart/form-data"
                      name="upload_form" class="file-upload"
                      id="fileUploadForm">
                    <input type="file" id="inFile" multiple name="inFile"/>
                </form>
            </div>
        <?php
        endif; ?>
    </div>
</div>
