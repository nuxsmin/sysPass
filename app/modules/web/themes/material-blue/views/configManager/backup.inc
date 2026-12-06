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
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var callable $_getRoute
 * @var TemplateInterface $this
 */

/** @var SpConfigKit $ui */
$ui = require __DIR__ . '/config-kit.inc';
$backId = 'btnBack-backup';

$hasBackup = (bool)$_getvar('hasBackup');
$hasExport = (bool)$_getvar('hasExport');
$isAdminApp = (bool)$_getvar('ctx_userIsAdminApp');
$canDownloadExport = $isAdminApp || (bool)$_getvar('isDemo');

$ui->rootStart('config-backup');

if ($_getvar('pharIsAvailable') !== true) {
    $ui->notice('warning', [
        sprintf(__('The \'%s\' extension is unavailable'), 'phar'),
        __('This extension is needed to build the application\'s backup files'),
    ]);
}

$ui->sectionStart(
    'backup-application',
    __('Backup'),
    __('Create compressed archives of the database and application files, including configuration.'),
    'backup'
);

$backupRows = [
    $hasBackup
        ? [
            'label' => __('Available backup'),
            'value' => (string)$_getvar('lastBackupTime'),
            'status' => ['text' => __('Available'), 'tone' => 'success'],
        ]
        : [
            'label' => __('Available backup'),
            'value' => '',
            'status' => ['text' => __('Not created'), 'tone' => 'muted'],
        ],
];

if ($hasBackup && $isAdminApp) {
    $backupRows[] = [
        'label' => __('Download'),
        'html' => '<div class="sp-cfg-inline-actions">'
            . $ui->linkButton([
                'href' => $_getRoute('configBackup/downloadBackupDb'),
                'class' => 'download',
                'icon' => 'file_download',
                'label' => __('Download DB backup'),
                'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
            ])
            . $ui->linkButton([
                'href' => $_getRoute('configBackup/downloadBackupApp'),
                'class' => 'download',
                'icon' => 'file_download',
                'label' => __('Download sysPass backup'),
                'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
            ])
            . '</div>',
    ];
}

$ui->info($backupRows);

$ui->actions(
    [
        $ui->button([
            'type' => 'button',
            'variant' => 'primary',
            'class' => 'btn-action',
            'icon' => 'backup',
            'label' => __('Create backup'),
            'attrs' => [
                'data-onclick' => 'config/backup',
                'data-action-route' => 'configBackup/fileBackup',
            ],
        ]),
        $ui->help(
            'backup-application',
            __('Backup'),
            [
                __('The backup allows you to save and download sysPass database and application files including its configuration.'),
                __('With this method it\'s possible to either save all sysPass data in another place or use it to make the application portable.'),
            ],
            false
        ),
    ],
    [
        'note' => __('Creating a new backup replaces previous backup files after completion. Existing files remain available if creation fails.'),
    ]
);

$ui->sectionEnd();

$ui->sectionStart(
    'backup-export',
    $ui->label(__('Export accounts'), 'Export Accounts'),
    __('Export accounts, clients, categories and tags into a compressed XML file for another sysPass instance.'),
    'import_export'
);

$exportRows = [
    $hasExport
        ? [
            'label' => __('Available export'),
            'value' => (string)$_getvar('lastExportTime'),
            'status' => ['text' => __('Available'), 'tone' => 'success'],
        ]
        : [
            'label' => __('Available export'),
            'value' => '',
            'status' => ['text' => __('Not created'), 'tone' => 'muted'],
        ],
];

if ($hasExport && $canDownloadExport) {
    $exportRows[] = [
        'label' => __('Download'),
        'html' => '<div class="sp-cfg-inline-actions">'
            . $ui->linkButton([
                'href' => $_getRoute('configBackup/downloadExport'),
                'class' => 'download',
                'icon' => 'file_download',
                'label' => sprintf(__('Download XML (%s)'), $_getvar('siteName')),
                'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
            ])
            . '</div>',
    ];
}

$ui->info($exportRows);
?>

<form method="post" name="frmExport" id="frmExport" class="form-action sp-cfg-form"
      data-onsubmit="config/export"
      data-action-route="configBackup/xmlExport">
    <?php
    $ui->field([
        'id' => 'export-password',
        'name' => 'exportPwd',
        'password' => 'full',
        'width' => 'md',
        'label' => $ui->label(__('Export password'), 'Export Password'),
        'help' => __('It\'s possible to set an export password to save all the encrypted data in the XML file.'),
        'attrs' => [
            'maxlength' => 255,
            'autocomplete' => 'new-password',
        ],
    ]);

    $ui->field([
        'id' => 'export-password_repeat',
        'name' => 'exportPwdR',
        'type' => 'password',
        'width' => 'md',
        'label' => $ui->label(__('Export password (repeat)'), 'Export Password (repeat)'),
        'attrs' => [
            'maxlength' => 255,
            'autocomplete' => 'new-password',
        ],
    ]);

    $ui->actions(
        [
            $ui->button([
                'type' => 'submit',
                'form' => 'frmExport',
                'variant' => 'primary',
                'icon' => 'import_export',
                'label' => __('Export accounts'),
            ]),
            $ui->help(
                'backup-export',
                $ui->label(__('Export accounts'), 'Export Accounts'),
                [
                    __('The accounts export allows you to save the accounts and their data in XML format to be imported in another sysPass instance.'),
                    __('Exported items are accounts, clients, categories and tags.'),
                    __('Accounts\' password are exported in an encrypted way for better security.'),
                    __('It\'s possible to set an export password to save all the encrypted data in the XML file.'),
                ],
                false
            ),
        ],
        [
            'note' => __('Exporting replaces the previous export file once validation succeeds.'),
        ]
    );
    ?>
</form>

<?php
$ui->sectionEnd();

require __DIR__ . '/back-action.inc';
$ui->rootEnd();
