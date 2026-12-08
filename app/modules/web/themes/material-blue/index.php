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

$tokens = json_decode((string)file_get_contents(__DIR__ . '/tokens/tokens.json'), true, flags: JSON_THROW_ON_ERROR);

return [
    'name' => 'Material Blue',
    'creator' => 'nuxsmin',
    'version' => '3.0.15',
    'targetversion' => '3.0.0',
    'themeColors' => [
        'light' => $tokens['themes']['light']['background'],
        'dark' => $tokens['themes']['dark']['background'],
    ],
    'js' => [
        'bootstrap-material-datetimepicker.min.js',
        'material.min.js',
        'mdl-jquery-modal-dialog.min.js',
        'app-theme.min.js',
        'management-accessibility.js'
    ],
    'css' => [
        'fonts.min.css',
        'material.min.css',
        'mdl-datetimepicker.min.css',
        'mdl-jquery-modal-dialog.min.css',
        'selectize-custom.min.css',
        'toastr.min.css',
        'styles.min.css',
        'totp.min.css'
    ]
];
