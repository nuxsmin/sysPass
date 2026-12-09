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
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

/** @var ConfigKit $ui */
$ui = $_getvar('ui') ?? new ConfigKit();
$backId = 'btnBack-general';

$ui->rootStart('config-general');
?>
<form method="post" name="frmConfig" id="frmConfig" class="form-action sp-cfg-form"
      data-onsubmit="config/save"
      data-action-route="configGeneral/save"
      data-appearance-save="site_theme_mode"
      data-hash="">

    <?php
    include $this->includeTemplate('general-site');
    include $this->includeTemplate('general-events');
    include $this->includeTemplate('general-proxy');
    include $this->includeTemplate('general-auth');

    $ui->actions([
        $ui->button([
            'type' => 'submit',
            'form' => 'frmConfig',
            'id' => 'btnSave-general',
            'variant' => 'primary',
            'label' => __('Save settings'),
        ]),
        $ui->backButton($backId),
    ]);
    ?>
</form>
<div role="status" data-appearance-save-status="frmConfig"
     data-pending-message="<?= htmlspecialchars(__('Saving settings…'), ENT_QUOTES, 'UTF-8') ?>"></div>

<?php
$ui->rootEnd();
