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
$backId = 'btnBack-mail';
$securityValues = $_getvar('mailSecurity') ?? [];
$securityOptions = $securityValues ? array_combine($securityValues, $securityValues) : [];
$hasSavedPassword = ($configData->getMailPass() ?? '') !== '';

$ui->rootStart('config-mail');
?>
<form method="post" name="frmMail" id="frmMail" class="form-action sp-cfg-form"
      data-onsubmit="config/save"
      data-action-route="configMail/save"
      data-hash="">

    <?php
    $ui->sectionStart('mail-config', __('Mail'), null, 'mail');

    $ui->toggle([
        'id' => 'mail_enabled',
        'label' => __('Enable email notifications'),
        'description' => __('Enables sending application notifications and access requests by email.'),
        'checked' => $configData->isMailEnabled(),
    ]);

    $ui->dependentsStart('mail_enabled', __('Enable email notifications'));

    $ui->toggle([
        'id' => 'mail_requests_enabled',
        'label' => __('Enable requests by email'),
        'description' => __(
            'Allows users to request for either modifications to existing accounts or access to accounts which they have no rights on.'
        ),
        'checked' => $configData->isMailRequestsEnabled(),
    ]);

    $ui->groupStart('mail-server-group', __('SMTP server'));

    $ui->field([
        'id' => 'mail_server',
        'name' => 'mail_server',
        'type' => 'text',
        'width' => 'lg',
        'mono' => true,
        'label' => __('Server'),
        'value' => $configData->getMailServer() ?? '',
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $ui->field([
        'id' => 'mail_port',
        'name' => 'mail_port',
        'type' => 'number',
        'width' => 'xs',
        'label' => __('Port'),
        'value' => $configData->getMailPort(),
        'attrs' => [
            'pattern' => '[0-9]{1,5}',
            'maxlength' => 5,
        ],
    ]);

    $ui->select([
        'id' => 'sel-mailsecurity',
        'name' => 'mail_security',
        'label' => __('Security'),
        'placeholder' => __('Disabled'),
        'options' => $securityOptions,
        'selected' => [$configData->getMailSecurity() ?? ''],
        'class' => 'select-box-deselect',
        'width' => 'sm',
    ]);

    $ui->toggle([
        'id' => 'mail_auth_enabled',
        'label' => $ui->label(__('Enable authentication'), 'Enable Authentication'),
        'checked' => $configData->isMailAuthenabled(),
    ]);

    $ui->dependentsStart('mail_auth_enabled', $ui->label(__('Enable authentication'), 'Enable Authentication'));

    $ui->field([
        'id' => 'mail_user',
        'name' => 'mail_user',
        'type' => 'text',
        'width' => 'md',
        'label' => __('User'),
        'value' => $configData->getMailUser() ?? '',
        'attrs' => [
            'maxlength' => 50,
        ],
    ]);

    $ui->field([
        'id' => 'mail_pass',
        'name' => 'mail_pass',
        'password' => 'full',
        'width' => 'md',
        'label' => __('Password'),
        'value' => $hasSavedPassword ? '***' : '',
        'attrs' => [
            'maxlength' => 128,
            'autocomplete' => 'new-password',
        ],
    ]);

    $ui->dependentsEnd();
    $ui->groupEnd();

    $ui->groupStart('mail-notifications-group', __('Notifications'));

    $ui->field([
        'id' => 'mail_from',
        'name' => 'mail_from',
        'type' => 'email',
        'width' => 'lg',
        'label' => __('Sender email address'),
        'value' => $configData->getMailFrom() ?? '',
        'attrs' => [
            'maxlength' => 128,
        ],
    ]);

    $ui->tags([
        'id' => 'mail_recipients',
        'name' => 'mail_recipients',
        'class' => 'select-items-tag',
        'width' => 'lg',
        'label' => __('Recipients'),
        'value' => implode(',', $configData->getMailRecipients() ?? []),
        'hint' => __('The first recipient address is used when sending a test email.'),
    ]);

    $ui->select([
        'id' => 'mail_events',
        'name' => 'mail_events[]',
        'label' => __('Events'),
        'items' => $_getvar('mailEvents'),
        'useNameAsValue' => true,
        'multiple' => true,
        'width' => 'xl',
        'data' => ['create' => 'true'],
    ]);

    $ui->groupEnd();
    $ui->dependentsEnd();

    $ui->sectionEnd();

    $ui->actions(
        [
            $ui->button([
                'type' => 'submit',
                'form' => 'frmMail',
                'variant' => 'primary',
                'label' => __('Save settings'),
            ]),
            $ui->button([
                'type' => 'button',
                'variant' => 'secondary',
                'class' => 'btn-action',
                'label' => __('Send test email'),
                'attrs' => [
                    'data-onclick' => 'config/mailCheck',
                    'data-action-route' => 'configMail/check',
                    'data-src' => '#frmMail',
                ],
            ]),
            $ui->backButton($backId),
        ],
        [
            'label' => __('Mail configuration actions'),
        ]
    );
    ?>
</form>

<?php
$ui->rootEnd();
