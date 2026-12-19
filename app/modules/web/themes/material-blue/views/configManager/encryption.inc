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
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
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
$backId = 'btnBack-encryption';

$lastUpdateMPass = (int)$_getvar('lastUpdateMPass');
$tempMasterPassTime = (int)$_getvar('tempMasterPassTime');
$tempMasterMaxTime = (int)$_getvar('tempMasterMaxTime');
$attempts = (string)$_getvar('tempMasterAttempts');
$attemptsCount = ctype_digit($attempts) ? (int)$attempts : null;
$validUntilValue = $tempMasterMaxTime > 0 ? date('r', $tempMasterMaxTime) : '';

if ($tempMasterPassTime <= 0 && $tempMasterMaxTime <= 0) {
    $validUntilStatus = ['text' => __('Not generated'), 'tone' => 'muted'];
} elseif ($attemptsCount !== null && $attemptsCount >= TemporaryMasterPassService::MAX_ATTEMPTS) {
    $validUntilStatus = ['text' => __('Expired (maximum attempts reached)'), 'tone' => 'error'];
} elseif ($tempMasterMaxTime > 0 && time() >= $tempMasterMaxTime) {
    $validUntilStatus = ['text' => __('Expired'), 'tone' => 'error'];
} elseif ($tempMasterPassTime <= 0 || $tempMasterMaxTime <= 0) {
    $validUntilStatus = ['text' => __('Cannot verify status without both dates'), 'tone' => 'error'];
} elseif ($attemptsCount === null) {
    $validUntilStatus = ['text' => __('Cannot verify status without the failed attempt count'), 'tone' => 'error'];
} else {
    $validUntilStatus = ['text' => __('Active'), 'tone' => 'success'];
}

$mailEnabled = $configData->isMailEnabled();

$ui->rootStart('config-encryption');

$ui->sectionStart(
    'encryption-master',
    $ui->label(__('Master password'), 'Master Password'),
    null,
    'enhanced_encryption'
);

if ($lastUpdateMPass > 0) {
    $ui->info([
        [
            'label' => __('Last change'),
            'value' => date('r', $lastUpdateMPass),
        ],
    ]);
}

echo '<p class="sp-cfg-section__intro">' . $ui->esc(
    __('To change the master password, enable maintenance mode and run this CLI command:')
) . '</p>';
echo $ui->code('crypt-update-command', 'sp:crypt:update-master-password');

$ui->sectionEnd();

$ui->sectionStart(
    'encryption-temporary',
    $ui->label(__('Temporary password'), 'Temporary Password'),
    __(
        'The temporary password is used as a Master Password for the users that need to enter it during login. By this way there is no need to tell them the real Master Password.'
    ),
    'vpn_key'
);

$ui->groupStart('encryption-temporary-status', __('Current status'));
$ui->info([
    [
        'label' => __('Last change'),
        'value' => $tempMasterPassTime > 0 ? date('r', $tempMasterPassTime) : __('Not generated'),
    ],
    [
        'label' => __('Valid until'),
        'value' => $validUntilValue,
        'status' => $validUntilStatus,
    ],
    [
        'label' => __('Failed attempts'),
        'value' => $attemptsCount ?? __('Unavailable'),
    ],
    [
        'label' => __('Attempt limit'),
        'value' => TemporaryMasterPassService::MAX_ATTEMPTS,
    ],
]);
$ui->groupEnd();

$ui->groupStart('encryption-temporary-generate', __('Generation settings'));
?>
<form method="post" name="frmTempMasterPass" id="frmTempMasterPass"
      class="form-action sp-cfg-form"
      data-onsubmit="config/save"
      data-action-route="configEncryption/saveTemp"
      data-key-title="<?= $ui->esc(__('Temporary Password')) ?>"
      data-key-hint="<?= $ui->esc(__('Copy this temporary password now. It will not be shown again.')) ?>">
    <?php
    $ui->field([
        'id' => 'temporary_masterpass_maxtime',
        'name' => 'temporary_masterpass_maxtime',
        'type' => 'number',
        'width' => 'sm',
        'unit' => __('seconds'),
        'label' => __('Lifetime'),
        'value' => 3600,
        'required' => true,
        'attrs' => [
            'step' => 600,
            'pattern' => '[0-9]{2,6}',
        ],
    ]);

    $ui->toggle([
        'id' => 'temporary_masterpass_email',
        'label' => __('Send email'),
        'description' => __('Sends an email to all active users with an email address, or only to those in the selected group.'),
        'note' => !$mailEnabled
            ? __('Email delivery is unavailable while email notifications are disabled in Mail settings.')
            : null,
        'disabled' => !$mailEnabled,
    ]);

    $ui->dependentsStart('temporary_masterpass_email', __('Send email'));
    $ui->select([
        'id' => 'temporary_masterpass_group',
        'name' => 'temporary_masterpass_group',
        'label' => __('Group'),
        'placeholder' => __('All active users with email'),
        'items' => $_getvar('userGroups'),
        'class' => 'select-box-deselect',
        'width' => 'md',
        'disabled' => !$mailEnabled,
    ]);
    $ui->dependentsEnd();

    $ui->actions([
        $ui->button([
            'type' => 'submit',
            'form' => 'frmTempMasterPass',
            'variant' => 'primary',
            'label' => __('Generate temporary password'),
        ]),
    ]);
    ?>
</form>
<?php
$ui->groupEnd();
$ui->sectionEnd();

require __DIR__ . '/back-action.inc';
$ui->rootEnd();
