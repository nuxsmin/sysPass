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

$ui->sectionStart('general-events', __('Events'), null, 'view_headline');

$ui->toggle([
    'id' => 'log_enabled',
    'label' => __('Enable event log'),
    'description' => __('Saves the actions done by the application.'),
    'checked' => $configData->isLogEnabled(),
]);

$ui->dependentsStart('log_enabled', __('Enable event log'));
$ui->select([
    'id' => 'log_events',
    'name' => 'log_events[]',
    'label' => __('Events'),
    'items' => $_getvar('logEvents'),
    'useNameAsValue' => true,
    'multiple' => true,
    'width' => 'xl',
    'data' => ['create' => 'true'],
]);
$ui->dependentsEnd();

$ui->toggle([
    'id' => 'syslog_enabled',
    'label' => $ui->label(__('Enable syslog'), 'Enable Syslog'),
    'checked' => $configData->isSyslogEnabled(),
]);

$ui->toggle([
    'id' => 'remotesyslog_enabled',
    'label' => $ui->label(__('Enable remote syslog'), 'Enable Remote Syslog'),
    'checked' => $configData->isSyslogRemoteEnabled(),
]);

$ui->dependentsStart('remotesyslog_enabled', $ui->label(__('Enable remote syslog'), 'Enable Remote Syslog'));
$ui->field([
    'id' => 'remotesyslog_server',
    'name' => 'remotesyslog_server',
    'type' => 'text',
    'width' => 'lg',
    'mono' => true,
    'label' => __('Server'),
    'hint' => __('Hostname or IP address'),
    'value' => $configData->getSyslogServer() ?? '',
]);

$ui->field([
    'id' => 'remotesyslog_port',
    'name' => 'remotesyslog_port',
    'type' => 'number',
    'width' => 'xs',
    'label' => __('Port'),
    'value' => $configData->getSyslogPort(),
    'attrs' => [
        'max' => 65535,
        'step' => 1,
        'pattern' => '[0-9]{1,5}',
    ],
]);
$ui->dependentsEnd();

$ui->sectionEnd();
