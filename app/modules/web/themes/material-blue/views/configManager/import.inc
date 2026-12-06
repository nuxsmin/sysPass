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

use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Mvc\View\Components\SelectItem;

use function SP\__;

/** @var ThemeIconsInterface $icons */
/** @var callable $_getvar */
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fieldLabel = static function (string $translated, string $legacyKey): string {
    // Keep existing translations in catalogs that have yet to adopt sentence case.
    $legacy = __($legacyKey);
    return strcasecmp($translated, $legacyKey) === 0 && $legacy !== $legacyKey ? $legacy : $translated;
};
$helpIcon = $icons->help()->getIcon();
$backId = 'btnBack';
$assignments = [
    ['import_defaultuser', $fieldLabel(__('Default user'), 'Default User'), __('Select User'), 'sel-chosen-user', 'users',
        __('Sets the default user for the accounts imported.')],
    ['import_defaultgroup', $fieldLabel(__('Default group'), 'Default Group'), __('Select Group'), 'sel-chosen-usergroup', 'userGroups',
        __('Sets the default group for the accounts imported.')],
];
$passwords = [
    ['importPwd', $fieldLabel(__('Import password'), 'Import Password'), __('It\'s only needed for sysPass XML files that have been encrypted.')],
    ['importMasterPwd', $fieldLabel(__('Master password'), 'Master Password'), __(
        'It\'s only needed for sysPass XML files that have been encrypted with a different master password from the current one.'
    )],
];
$fieldHelp = static function (string $id, string $label, string $text) use ($escape, $helpIcon): void { ?>
    <details class="sp-import-field-help">
        <summary aria-label="<?= $escape(__('Help') . ' – ' . $label) ?>">
            <i class="material-icons" aria-hidden="true"><?= $escape($helpIcon) ?></i>
        </summary>
        <p id="<?= $escape($id) ?>-help"><?= $escape($text) ?></p>
    </details>
<?php };
?>

<section class="sp-config-import" aria-labelledby="config-import-title">
    <header class="sp-import-heading">
        <h2 id="config-import-title" class="sp-settings-heading"><?= $escape(__('Import accounts')) ?></h2>
        <button id="help_import_button" type="button" class="btn-help mdl-button mdl-js-button mdl-button--icon"
                title="<?= $escape(__('Import help')) ?>" aria-label="<?= $escape(__('Import help')) ?>"
                data-help="help-import">
            <i class="material-icons" aria-hidden="true"><?= $escape($helpIcon) ?></i>
        </button>
    </header>
    <div for="help-import" class="help-box" title="<?= $escape(__('Import accounts')) ?>">
        <div class="help-container">
            <p class="help-text"><?= $escape(__('Allows to import Accounts, Categories and Clients from XML or CSV files.')) ?></p>
            <p class="help-text"><?= $escape(__('Supported XML file formats are: sysPass, KeePass and KeePassX')) ?></p>
            <p class="help-text"><?= $escape(__('Configure the options, select your files, then choose Import accounts.')) ?></p>
            <p class="help-text"><?= $escape(__(
                'For KeePass or KeePassX files, client name will be KeePass or KeePassX and category name like groups name.'
            )) ?></p>
            <p class="help-text"><?= $escape(__('The CSV import file requires the following format:')) ?></p>
            <p class="help-text"><code><?= $escape(__('"account_name";"client";"category";"url";"user";"password";"notes"')) ?></code></p>
            <p class="help-text"><?= $escape(__(
                'In all cases, if the client or category do not exist they will be created automatically.'
            )) ?></p>
        </div>
    </div>

    <section class="sp-import-section" aria-labelledby="import-assignment-title">
        <h3 id="import-assignment-title"><?= $escape(__('Account assignment')) ?></h3>
        <table class="data tblConfig" role="presentation">
            <?php foreach ($assignments as [$id, $label, $placeholder, $class, $source, $help]): ?>
                <tr>
                    <td class="descField">
                        <label for="<?= $escape($id) ?>"><?= $escape($label) ?></label>
                        <?php $fieldHelp($id, $label, $help); ?>
                    </td>
                    <td class="valField">
                        <select id="<?= $escape($id) ?>" name="<?= $escape($id) ?>"
                                class="select-box sp-selectize-bordered <?= $escape($class) ?>" aria-describedby="<?= $escape($id) ?>-help" required>
                            <option value=""><?= $escape($placeholder) ?></option>
                            <?php /** @var SelectItem $item */ ?>
                            <?php foreach ($_getvar($source) as $item): ?>
                                <option value="<?= $escape($item->getId()) ?>" <?= $item->isSelected() ? 'selected' : '' ?>>
                                    <?= $escape($item->getName()) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </section>

    <section class="sp-import-section" aria-labelledby="import-options-title">
        <h3 id="import-options-title"><?= $escape(__('Import format and options')) ?></h3>
        <p><?= $escape(__('The file format is detected during import. Use the options that apply to your files.')) ?></p>
        <h4>CSV</h4>
        <table class="data tblConfig" role="presentation">
            <tr>
                <td class="descField">
                    <label for="csvDelimiter"><?= $escape(__('CSV delimiter')) ?></label>
                    <?php $fieldHelp('csvDelimiter', __('CSV delimiter'), __('It\'s only needed for CSV files.')); ?>
                </td>
                <td class="valField">
                    <div class="mdl-textfield mdl-js-textfield sp-import-delimiter">
                        <input id="csvDelimiter" name="csvDelimiter" type="text" class="mdl-textfield__input"
                               aria-describedby="csvDelimiter-help" maxlength="1" value=";"/>
                    </div>
                </td>
            </tr>
        </table>

        <h4>XML</h4>
        <table class="data tblConfig" role="presentation">
            <?php foreach ($passwords as [$id, $label, $help]): ?>
                <tr>
                    <td class="descField">
                        <label for="<?= $escape($id) ?>"><?= $escape($label) ?></label>
                        <?php $fieldHelp($id, $label, $help); ?>
                    </td>
                    <td class="valField">
                        <div class="sp-import-password">
                            <div class="mdl-textfield mdl-js-textfield">
                                <input id="<?= $escape($id) ?>" name="<?= $escape($id) ?>" type="password"
                                       class="mdl-textfield__input passwordfield__input-show"
                                       aria-describedby="<?= $escape($id) ?>-help" maxlength="255"/>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </section>

    <section class="sp-import-section" aria-labelledby="import-file-title">
        <h3 id="import-file-title"><?= $escape(__('Import file')) ?></h3>
        <p id="import-file-hint"><?= $escape(__('Choose or drop up to five CSV or XML files.')) ?></p>
        <button id="drop-import-files" type="button" class="sp-import-picker"
                aria-describedby="import-file-hint" data-action-route="configImport/import">
            <!-- Bootstrap Icons upload; see docs/licenses/bootstrap-icons-MIT.txt. -->
            <svg width="20" height="20" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true" focusable="false">
                <path d="M.5 9.9a.5.5 0 0 1 .5.5v3a.5.5 0 0 0 .5.5h13a.5.5 0 0 0 .5-.5v-3a.5.5 0 0 1 1 0v3a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 0 13.4v-3a.5.5 0 0 1 .5-.5z"/>
                <path d="M7.646 1.146a.5.5 0 0 1 .708 0l3 3a.5.5 0 0 1-.708.708L8.5 2.707V11.5a.5.5 0 0 1-1 0V2.707L5.354 4.854a.5.5 0 1 1-.708-.708l3-3z"/>
            </svg>
            <span data-import-picker-label data-browse="<?= $escape(__('Browse files')) ?>"
                  data-replace="<?= $escape(__('Replace files')) ?>"><?= $escape(__('Browse files')) ?></span>
        </button>
        <form method="post" enctype="multipart/form-data" name="upload_form" id="fileUploadForm">
            <input id="inFile" type="file" name="inFile" multiple aria-label="<?= $escape(__('Import file')) ?>"/>
        </form>
        <div role="status">
            <ul id="import-selection" aria-label="<?= $escape(__('Selected files')) ?>"></ul>
            <p id="import-assignment-required" hidden><?= $escape(__('Select a default user and group to continue.')) ?></p>
        </div>
        <button id="start-import" type="button" class="mdl-button mdl-js-button sp-btn-primary" disabled>
            <?= $escape(__('Import accounts')) ?>
        </button>
        <p id="import-progress" role="status" tabindex="-1"
           data-pending="<?= $escape(__('Uploading files and importing accounts…')) ?>"></p>
        <ul id="import-results" role="log" tabindex="-1" aria-label="<?= $escape(__('Import results')) ?>"
            data-unconfirmed="<?= $escape(__('The import result could not be confirmed. Check the event log before trying again.')) ?>"></ul>
    </section>

    <?php require __DIR__ . '/back-action.inc'; ?>
</section>
