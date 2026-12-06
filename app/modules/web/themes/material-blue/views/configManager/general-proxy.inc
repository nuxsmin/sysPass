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

$ui->sectionStart('general-proxy', __('Proxy'), null, 'device_hub');

$ui->toggle([
    'id' => 'proxy_enabled',
    'label' => $ui->label(__('Use proxy'), 'Use Proxy'),
    'description' => __('Use a proxy server for checking out for updates and notifications.'),
    'checked' => $configData->isProxyEnabled(),
]);

$ui->dependentsStart('proxy_enabled', $ui->label(__('Use proxy'), 'Use Proxy'));

$ui->field([
    'id' => 'proxy_server',
    'name' => 'proxy_server',
    'type' => 'text',
    'width' => 'lg',
    'mono' => true,
    'label' => __('Server'),
    'value' => $configData->getProxyServer() ?? '',
    'attrs' => [
        'maxlength' => 128,
    ],
]);

$ui->field([
    'id' => 'proxy_port',
    'name' => 'proxy_port',
    'type' => 'number',
    'width' => 'xs',
    'label' => __('Port'),
    'value' => $configData->getProxyPort(),
    'attrs' => [
        'pattern' => '[0-9]{1,5}',
        'maxlength' => 128,
    ],
]);

$ui->field([
    'id' => 'proxy_user',
    'name' => 'proxy_user',
    'type' => 'text',
    'width' => 'md',
    'label' => __('User'),
    'value' => $configData->getProxyUser() ?? '',
    'attrs' => [
        'maxlength' => 128,
    ],
]);

$ui->field([
    'id' => 'proxy_pass',
    'name' => 'proxy_pass',
    'password' => 'full',
    'width' => 'md',
    'label' => __('Password'),
    'value' => $configData->getProxyPass() ? '***' : '',
    'attrs' => [
        'maxlength' => 128,
        'autocomplete' => 'new-password',
    ],
]);

$ui->dependentsEnd();
$ui->sectionEnd();
