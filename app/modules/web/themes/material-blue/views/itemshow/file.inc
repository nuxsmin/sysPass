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
 * @var FileDto $fileDto
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Account\Dtos\FileDto;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

$fileDto = $_getvar('fileData');
$isImage = (bool)$_getvar('isImage');
$fileName = $fileDto instanceof FileDto ? (string)$fileDto->name : '';
$fileType = $fileDto instanceof FileDto ? (string)$fileDto->type : '';
$escapedName = htmlspecialchars($fileName, ENT_QUOTES);
$escapedType = htmlspecialchars($fileType, ENT_QUOTES);
$closeLabel = htmlspecialchars(__('Close preview'), ENT_QUOTES);
$popupClass = $isImage
    ? 'image sp-dialog sp-attachment-preview sp-attachment-preview--image'
    : 'sp-dialog sp-attachment-preview sp-attachment-preview--text';
?>

<div id="box-popup"
     class="<?php echo $popupClass; ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="box-popup-title">
    <div class="sp-attachment-preview__header">
        <div class="title"
             id="box-popup-title"
             role="heading"
             aria-level="2"><?php echo $escapedName; ?></div>
        <button type="button"
                class="btn-popup-close sp-attachment-preview__close"
                title="<?php echo $closeLabel; ?>"
                aria-label="<?php echo $closeLabel; ?>">
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </div>

    <div class="sp-attachment-preview__body">
        <?php if ($isImage): ?>
            <img class="sp-attachment-preview__img"
                 alt="<?php echo $escapedName; ?>"
                 src="data:<?php echo $escapedType; ?>;base64,<?php echo htmlspecialchars(trim((string)$_getvar('data')), ENT_QUOTES); ?>"/>
        <?php else: ?>
            <pre class="sp-attachment-preview__pre"><?php echo (string)$_getvar('data'); ?></pre>
        <?php endif; ?>
    </div>
</div>

