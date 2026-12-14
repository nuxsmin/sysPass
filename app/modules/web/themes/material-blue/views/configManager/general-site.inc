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

if (!$_getvar('curlIsAvailable')) {
    $ui->notice('warning', [
        sprintf(__('The \'%s\' extension is unavailable'), 'curl'),
        __('This extension is needed to check for sysPass updates and notices'),
    ]);
}

$ui->sectionStart('general-site', __('Site'), null, 'home');

$ui->select([
    'id' => 'sel-sitelang',
    'name' => 'site_lang',
    'label' => __('Language'),
    'items' => $_getvar('langs'),
    'class' => 'sel-chosen-ns',
    'width' => 'md',
    'help' => [
        __('Sets the global app language. You can set a per user language on preferences.'),
        __('To improve/add translations, you can get involved at https://poeditor.com/join/project/fmlsBuugyv'),
    ],
]);

$ui->select([
    'id' => 'sel-sitetheme',
    'name' => 'site_theme',
    'label' => $ui->label(__('Visual theme'), 'Visual Theme'),
    'items' => $_getvar('themes'),
    'class' => 'sel-chosen-ns',
    'width' => 'md',
    'help' => __('Sets the global application visual theme. You can set a per user visual theme on preferences.'),
]);

$ui->select([
    'id' => 'sel-site-theme-mode',
    'name' => 'site_theme_mode',
    'label' => __('Appearance'),
    'options' => [
        'default' => __('Default appearance'),
        'light' => __('Light'),
        'dark' => __('Dark'),
        'auto' => __('System'),
    ],
    'selected' => [$configData->getSiteThemeMode() ?? 'default'],
    'class' => 'sel-chosen-ns',
    'width' => 'md',
]);

$ui->field([
    'id' => 'session_timeout',
    'name' => 'session_timeout',
    'type' => 'number',
    'width' => 'xs',
    'unit' => __('seconds'),
    'label' => __('Session timeout'),
    'value' => $configData->getSessionTimeout(),
    'required' => true,
    'attrs' => [
        'min' => 0,
        'step' => 300,
        'pattern' => '[0-9]{2,4}',
        'maxlength' => 5,
    ],
]);

$ui->field([
    'id' => 'app_url',
    'name' => 'app_url',
    'type' => 'url',
    'width' => 'xl',
    'mono' => true,
    'label' => __('Application URL'),
    'value' => $configData->getApplicationUrl() ?? '',
    'help' => __('Sets the application URL when accessing through a reverse proxy or load balancer.'),
    'attrs' => [
        'pattern' => '^https?://.*',
    ],
]);

$ui->groupStart('general-site-options', __('Site options'));

$ui->toggle([
    'id' => 'https_enabled',
    'label' => __('Force HTTPS'),
    'description' => __('It forces the use of HTTPS on all the connections'),
    'checked' => $configData->isHttpsEnabled(),
]);

$ui->toggle([
    'id' => 'debug_enabled',
    'label' => __('Enable debug'),
    'description' => __('Displays some information about application configuration and performance.'),
    'checked' => $configData->isDebug(),
]);

$ui->toggle([
    'id' => 'maintenance_enabled',
    'label' => __('Maintenance mode'),
    'description' => [
        __('New sign-ins are unavailable during maintenance. If your authorized session still holds the maintenance lock, turn off Maintenance mode under Configuration → General → Site options and save.'),
        __('If that session is unavailable, a server operator can end maintenance once the work is complete. Set <maintenance>0</maintenance> in app/config/config.xml, then remove app/config/.lock and app/cache/config.cache if present.'),
    ],
    'checked' => $configData->isMaintenance(),
]);

$ui->toggle([
    'id' => 'check_updates_enabled',
    'label' => __('Check for updates'),
    'description' => __('Check for application updates (only for administrators).'),
    'checked' => $configData->isCheckUpdates(),
]);

$ui->toggle([
    'id' => 'check_notices_enabled',
    'label' => __('Check for notifications'),
    'description' => __('Check if there are either sysPass security or warning notices (only for administrators).'),
    'checked' => $configData->isCheckNotices(),
]);

$ui->toggle([
    'id' => 'encrypt_session_enabled',
    'label' => $ui->label(__('Encrypt session'), 'Encrypt Session'),
    'description' => [
        __('Encrypt PHP session data'),
        __('This feature increases the PHP sessions security, because the stored data won\'t be readable.'),
    ],
    'checked' => $configData->isEncryptSession(),
]);

$ui->groupEnd();
$ui->sectionEnd();
