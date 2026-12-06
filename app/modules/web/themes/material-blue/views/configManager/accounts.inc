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
 * @var TemplateInterface $this
 */

/** @var SpConfigKit $ui */
$ui = require __DIR__ . '/config-kit.inc';
$showAccounts = $_getvar('showAccounts') ?? true;
$showWiki = $_getvar('showWiki') ?? true;
$backId = 'btnBack-accounts';

$ui->rootStart('config-accounts');

if ($showAccounts):
    if ($_getvar('gdIsAvailable') !== true) {
        $ui->notice('warning', [
            sprintf(__('The \'%s\' extension is unavailable'), 'gd'),
            __('This extension is needed to display passwords as images'),
        ]);
    }
    ?>
    <form method="post" name="frmAccounts" id="frmAccounts" class="form-action sp-cfg-form"
          data-onsubmit="config/save"
          data-action-route="configAccount/save"
          data-hash="">
        <?php
        $ui->sectionStart('accounts-searching', __('Searching'), null, 'search');

        $ui->field([
            'id' => 'account_count',
            'name' => 'account_count',
            'type' => 'number',
            'width' => 'xs',
            'label' => __('Results per page'),
            'value' => $configData->getAccountCount(),
            'required' => true,
            'help' => __('Number of results per page to display when performing a search.'),
            'attrs' => [
                'step' => 6,
                'pattern' => '[0-9]{1,5}',
                'maxlength' => 5,
            ],
        ]);

        $ui->toggle([
            'id' => 'account_link_enabled',
            'label' => __('Account name as link'),
            'description' => __('Enables to use the account name as a link to account details.'),
            'checked' => $configData->isAccountLink(),
        ]);

        $ui->toggle([
            'id' => 'account_globalsearch_enabled',
            'label' => __('Global searches'),
            'description' => __(
                'Allows the users to do searches that includes all accounts, they won\'t be able to display the account details if they don\'t have permission.'
            ),
            'checked' => $configData->isGlobalSearch(),
        ]);

        $ui->toggle([
            'id' => 'account_passtoimage_enabled',
            'label' => __('Image to show password'),
            'description' => [
                __('Generate an image with a text of the account password.'),
                __('Useful for environments where copying a password to clipboard is a security risk.'),
            ],
            'checked' => $configData->isAccountPassToImage(),
        ]);

        $ui->toggle([
            'id' => 'account_resultsascards_enabled',
            'label' => $ui->label(__('Results as cards'), 'Results like Cards', 'Results as cards'),
            'description' => __('Displays account\'s search results on a card like format.'),
            'checked' => $configData->isResultsAsCards(),
        ]);

        $ui->toggle([
            'id' => 'account_fullgroup_access_enabled',
            'label' => $ui->label(__('Secondary groups access'), 'Secondary Groups Access'),
            'description' => [
                __('Grants access to users that are included in secondary groups.'),
                __('By default, user in a secondary group is granted if the secondary group is set as user\'s main group.'),
            ],
            'checked' => $configData->isAccountFullGroupAccess(),
        ]);

        $ui->toggle([
            'id' => 'account_expire_enabled',
            'label' => __('Accounts password expiry'),
            'description' => __('Enables the accounts password expiry date.'),
            'checked' => $configData->isAccountExpireEnabled(),
        ]);

        $ui->dependentsStart('account_expire_enabled', __('Accounts password expiry'));
        $ui->field([
            'id' => 'account_expire_time',
            'name' => 'account_expire_time',
            'type' => 'number',
            'width' => 'xs',
            'unit' => __('days'),
            'label' => __('Password expiry time'),
            'value' => $configData->getAccountExpireTime() / 24 / 3600,
            'help' => __('Number of days for account\'s password expiry date.'),
            'attrs' => [
                'pattern' => '[0-9]{1,3}',
            ],
        ]);
        $ui->dependentsEnd();

        $ui->sectionEnd();

        $ui->sectionStart('accounts-publiclinks', $ui->label(__('Public links'), 'Public Links'), null, 'link');

        $ui->toggle([
            'id' => 'publiclinks_enabled',
            'label' => $ui->label(__('Enable public links'), 'Enable Public Links'),
            'description' => [
                __('Enables the ability to create public links to view an account\'s details'),
                __('Linked accounts will be visible by anyone that have the link.'),
                __('In order to create links, users must have activated the option on their profiles.'),
            ],
            'checked' => $configData->isPublinksEnabled(),
        ]);

        $ui->dependentsStart('publiclinks_enabled', $ui->label(__('Public links'), 'Public Links'));
        $ui->toggle([
            'id' => 'publiclinks_image_enabled',
            'label' => __('Use an image for password'),
            'description' => __('The account password is shown as image.'),
            'checked' => $configData->isPublinksImageEnabled(),
        ]);

        $ui->field([
            'id' => 'publiclinks_maxtime',
            'name' => 'publiclinks_maxtime',
            'type' => 'number',
            'width' => 'xs',
            'unit' => __('minutes'),
            'label' => __('Expire time'),
            'value' => $configData->getPublinksMaxTime() / 60,
            'attrs' => [
                'step' => 5,
                'pattern' => '[0-9]{1,5}',
                'maxlength' => 5,
            ],
        ]);

        $ui->field([
            'id' => 'publiclinks_maxviews',
            'name' => 'publiclinks_maxviews',
            'type' => 'number',
            'width' => 'xs',
            'label' => __('Maximum visits'),
            'value' => $configData->getPublinksMaxViews(),
            'attrs' => [
                'step' => 1,
                'pattern' => '[0-9]{1,5}',
                'maxlength' => 5,
            ],
        ]);
        $ui->dependentsEnd();

        $ui->sectionEnd();

        $ui->sectionStart('accounts-files', __('Files'), null, 'attachment');

        $ui->toggle([
            'id' => 'files_enabled',
            'label' => __('Files management'),
            'description' => __('Enables the uploading and downloading of accounts files.'),
            'checked' => $configData->isFilesEnabled(),
        ]);

        $ui->dependentsStart('files_enabled', __('Files management'));
        $ui->select([
            'id' => 'files_allowed_mimetypes',
            'name' => 'files_allowed_mimetypes[]',
            'label' => __('Allowed MIME types'),
            'items' => $_getvar('mimeTypes'),
            'useNameAsValue' => true,
            'multiple' => true,
            'width' => 'xl',
            'data' => ['create' => 'true'],
            'help' => [
                __('Allowed file MIME types for uploading.'),
                __('In order to add more MIME types, you need to add them into mime.xml file within the config directory.'),
            ],
        ]);

        $ui->field([
            'id' => 'files_allowed_size',
            'name' => 'files_allowed_size',
            'type' => 'number',
            'width' => 'sm',
            'unit' => 'KB',
            'label' => __('Maximum file size'),
            'value' => $configData->getFilesAllowedSize(),
            'help' => [
                __('Sets the maximum file size for uploading.'),
                __('Absolute maximum is 16MB.'),
            ],
            'attrs' => [
                'step' => 512,
                'pattern' => '[0-9]{1,5}',
                'maxlength' => 5,
            ],
        ]);
        $ui->dependentsEnd();

        $ui->sectionEnd();

        $ui->actions([
            $ui->button([
                'type' => 'submit',
                'form' => 'frmAccounts',
                'variant' => 'primary',
                'icon' => 'save',
                'label' => __('Save account settings'),
            ]),
        ]);
        ?>
    </form>
<?php endif; ?>

<?php
if ($showWiki) {
    include $this->includeTemplate('wiki');
}

require __DIR__ . '/back-action.inc';
$ui->rootEnd();
