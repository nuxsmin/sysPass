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
use SP\Domain\Account\Dtos\AccountViewDto;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 * @var AccountViewDto $accountView
 * @var AccountPermission $accountAcl
 * @var ConfigDataInterface $configData
 */

$idLabel = $_getvar('accountIsHistory') ? __('Revision ID') : __('Account ID');
$metadataValue = static fn(?string $value): string => htmlspecialchars(
    $value === null || $value === '' ? __('Unavailable') : $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$counters = [
    [__('Views'), $accountView->countView],
    [__('Password decryptions'), $accountView->countDecrypt],
];
?>

<div id="data-details">
    <table class="data">
        <?php foreach ($counters as [$label, $count]): ?>
            <tr>
                <td class="descField"><?= htmlspecialchars($label, ENT_QUOTES) ?></td>
                <td class="valField sp-tabular">
                    <div class="lowres-title"><?= htmlspecialchars($label, ENT_QUOTES) ?></div>
                    <?= (int)$count ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <tr>
            <td class="descField"><?php
                echo __('Date Added'); ?></td>
            <td class="valField sp-tabular">
                <div class="lowres-title"><?php
                    echo __('Date Added'); ?></div>

                <?php
                echo $accountView->dateAdd ?>
            </td>
        </tr>

        <?php
        if ($_getvar('isModified') && $accountView->userEditName): ?>
            <tr>
                <td class="descField"><?php
                    echo __('Last Modification'); ?></td>
                <td class="valField sp-tabular">
                    <div class="lowres-title"><?php
                        echo __('Last Modification'); ?></div>

                    <?php
                    printf(
                        '%s (%s)',
                        $accountView->dateEdit,
                        htmlspecialchars((string)($accountView->userEditName ?? ''), ENT_QUOTES)
                    ); ?>
                </td>
            </tr>
        <?php
        endif; ?>

        <tr>
            <td class="descField"><?php
                echo __('Owner'); ?></td>
            <td class="valField sp-tabular">
                <div class="lowres-title"><?php
                    echo __('Owner'); ?></div>

                <?php
                echo $metadataValue($accountView->userName); ?>
            </td>
        </tr>
        <tr>
            <td class="descField"><?php
                echo __('Main Group'); ?></td>
            <td class="valField sp-tabular">
                <div class="lowres-title"><?php
                    echo __('Main Group'); ?></div>

                <?php
                echo $metadataValue($accountView->userGroupName); ?>
            </td>
        </tr>

        <?php
        if ($accountAcl->isModified()): ?>
            <tr>
                <td class="descField"><?php
                    echo __('Date Modified'); ?></td>
                <td class="valField sp-tabular">
                    <div class="lowres-title"><?php
                        echo __('Date Modified'); ?></div>

                    <?php
                    echo $accountView->dateEdit; ?>
                </td>
            </tr>
            <tr>
                <td class="descField"><?php
                    echo __('Editor'); ?></td>
                <td class="valField sp-tabular">
                    <div class="lowres-title"><?php
                        echo __('Editor'); ?></div>

                    <?php
                    echo htmlspecialchars((string)($accountView->userEditName ?? ''), ENT_QUOTES) ?: htmlspecialchars(
                        (string)($accountView->userEditLogin ?? ''),
                        ENT_QUOTES
                    ); ?>
                </td>
            </tr>
        <?php
        endif; ?>

        <tr>
            <td class="descField"><?php
                echo __('Password Date'); ?></td>
            <td class="valField sp-tabular">
                <div class="lowres-title"><?php
                    echo __('Password Date'); ?></div>

                <?php
                echo $metadataValue($_getvar('accountPassDate')); ?>
            </td>
        </tr>

        <?php
        if ($_getvar('accountPassDateChange')): ?>
            <tr>
                <td class="descField"><?php
                    echo __('Password Expiry Date'); ?></td>
                <td class="valField sp-tabular">
                    <div class="lowres-title"><?php
                        echo __('Password Expiry Date'); ?></div>

                    <?php
                    echo $_getvar('accountPassDateChange'); ?>
                </td>
            </tr>
        <?php
        endif; ?>
        <tr>
            <td class="descField"><?= htmlspecialchars($idLabel, ENT_QUOTES) ?></td>
            <td class="valField sp-tabular">
                <div class="lowres-title"><?= htmlspecialchars($idLabel, ENT_QUOTES) ?></div>

                <?php
                echo $accountView->id; ?>
            </td>
        </tr>
    </table>
</div>
