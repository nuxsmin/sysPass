<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Http\Providers\Uri;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\LatteRenderer;

use function SP\__;

final readonly class ConfigViewFactory
{
    public function __construct(
        private LatteRenderer $renderer,
        private ConfigDataInterface $config,
        private ConfigKit $labels,
    ) {
    }

    public function accounts(Html $backAction, ?Html $wiki): AccountsViewModel
    {
        $get = $this->renderer->get(...);
        $ui = $this->labels;
        $config = $this->config;

        return new AccountsViewModel(
            showAccounts: (bool)$get('showAccounts'),
            gdIsAvailable: (bool)$get('gdIsAvailable'),
            wiki: $wiki,
            mimeTypes: ConfigOptions::from($get('mimeTypes')),
            resultsAsCardsLabel: $ui->label(__('Results as cards'), 'Results like Cards', 'Results as cards'),
            secondaryGroupsAccessLabel: $ui->label(__('Secondary groups access'), 'Secondary Groups Access'),
            publicLinksLabel: $ui->label(__('Public links'), 'Public Links'),
            enablePublicLinksLabel: $ui->label(__('Enable public links'), 'Enable Public Links'),
            accountCount: $config->getAccountCount(),
            isAccountLink: $config->isAccountLink(),
            isGlobalSearch: $config->isGlobalSearch(),
            isAccountPassToImage: $config->isAccountPassToImage(),
            isResultsAsCards: $config->isResultsAsCards(),
            isAccountFullGroupAccess: $config->isAccountFullGroupAccess(),
            isAccountExpireEnabled: $config->isAccountExpireEnabled(),
            accountExpireTimeDays: $config->getAccountExpireTime() / 24 / 3600,
            isPublinksEnabled: $config->isPublinksEnabled(),
            isPublinksImageEnabled: $config->isPublinksImageEnabled(),
            publinksMaxTimeMinutes: $config->getPublinksMaxTime() / 60,
            publinksMaxViews: $config->getPublinksMaxViews(),
            isFilesEnabled: $config->isFilesEnabled(),
            filesAllowedSize: $config->getFilesAllowedSize(),
            backAction: $backAction,
        );
    }

    public function ldap(Html $backAction): LdapViewModel
    {
        $get = $this->renderer->get(...);
        $ui = $this->labels;
        $config = $this->config;

        return new LdapViewModel(
            ldapIsAvailable: (bool)$get('ldapIsAvailable'),
            hasBindPass: (bool)$config->getLdapBindPass(),
            serverTypes: ConfigOptions::from($get('serverTypes')),
            userGroups: ConfigOptions::from($get('userGroups'), $config->getLdapDefaultGroup()),
            userProfiles: ConfigOptions::from($get('userProfiles'), $config->getLdapDefaultProfile()),
            userAttributes: ConfigOptions::from($get('userAttributes')),
            groupAttributes: ConfigOptions::from($get('groupAttributes')),
            serverTypeLabel: $ui->label(__('Server type'), 'Server Type'),
            bindUserLabel: $ui->label(__('Bind user'), 'Bind User'),
            bindPasswordLabel: $ui->label(__('Bind password'), 'Bind Password'),
            defaultGroupLabel: $ui->label(__('Default group'), 'Default Group'),
            defaultProfileLabel: $ui->label(__('Default profile'), 'Default Profile'),
            advancedSettingsLabel: $ui->label(__('Advanced settings'), 'Advanced Settings'),
            userFilterLabel: $ui->label(__('User filter'), 'User Filter'),
            groupFilterLabel: $ui->label(__('Group filter'), 'Group Filter'),
            userAttributesLabel: $ui->label(__('User attributes'), 'User Attributes'),
            groupAttributesLabel: $ui->label(__('Group attributes'), 'Group Attributes'),
            loginAttributeLabel: $ui->label(__('Login attribute'), 'Login Attribute'),
            nameAttributeLabel: $ui->label(__('Name attribute'), 'Name Attribute'),
            importGroupsLabel: $ui->label(__('Import groups'), 'Import Groups'),
            groupNameAttributeLabel: $ui->label(__('Group name attribute'), 'Group Name Attribute'),
            isLdapEnabled: $config->isLdapEnabled(),
            isLdapTlsEnabled: $config->isLdapTlsEnabled(),
            ldapServer: $config->getLdapServer() ?? '',
            ldapBindUser: $config->getLdapBindUser() ?? '',
            ldapBase: $config->getLdapBase() ?? '',
            ldapGroup: $config->getLdapGroup() ?? '',
            ldapFilterUserObject: $config->getLdapFilterUserObject() ?? '',
            ldapFilterGroupObject: $config->getLdapFilterGroupObject() ?? '',
            backAction: $backAction,
        );
    }

    public function backup(Html $backAction): BackupViewModel
    {
        $get = $this->renderer->get(...);
        $ui = $this->labels;
        $admin = (bool)$get('ctx_userIsAdminApp');
        $route = static fn(string $name): string => (new Uri((string)$get('baseUrl')))
            ->addParam('r', 'configBackup/' . $name)->getUri();

        return new BackupViewModel(
            pharIsAvailable: (bool)$get('pharIsAvailable'),
            hasBackup: (bool)$get('hasBackup'),
            lastBackupTime: (string)$get('lastBackupTime'),
            downloadBackupDb: $get('hasBackup') && $admin ? $route('downloadBackupDb') : null,
            downloadBackupApp: $get('hasBackup') && $admin ? $route('downloadBackupApp') : null,
            hasExport: (bool)$get('hasExport'),
            lastExportTime: (string)$get('lastExportTime'),
            downloadExport: $get('hasExport') && ($admin || $get('isDemo')) ? $route('downloadExport') : null,
            siteName: (string)$get('siteName'),
            exportAccountsLabel: $ui->label(__('Export accounts'), 'Export Accounts'),
            exportPasswordLabel: $ui->label(__('Export password'), 'Export Password'),
            exportPasswordRepeatLabel: $ui->label(__('Export password (repeat)'), 'Export Password (repeat)'),
            backAction: $backAction,
        );
    }

    public function encryption(Html $backAction): EncryptionViewModel
    {
        $get = $this->renderer->get(...);
        $ui = $this->labels;
        $config = $this->config;
        $lastUpdate = (int)$get('lastUpdateMPass');
        $created = (int)$get('tempMasterPassTime');
        $expires = (int)$get('tempMasterMaxTime');
        $attempts = (string)$get('tempMasterAttempts');
        $count = ctype_digit($attempts) ? (int)$attempts : null;
        [$status, $tone] = match (true) {
            $created <= 0 && $expires <= 0 => [__('Not generated'), 'muted'],
            $count !== null && $count >= TemporaryMasterPassService::MAX_ATTEMPTS =>
                [__('Expired (maximum attempts reached)'), 'error'],
            $expires > 0 && time() >= $expires => [__('Expired'), 'error'],
            $created <= 0 || $expires <= 0 => [__('Cannot verify status without both dates'), 'error'],
            $count === null => [__('Cannot verify status without the failed attempt count'), 'error'],
            default => [__('Active'), 'success'],
        };

        return new EncryptionViewModel(
            lastUpdate: $lastUpdate > 0 ? date('r', $lastUpdate) : null,
            created: $created > 0 ? date('r', $created) : null,
            expires: $expires > 0 ? date('r', $expires) : null,
            attempts: $count,
            limit: TemporaryMasterPassService::MAX_ATTEMPTS,
            status: $status,
            tone: $tone,
            statusIcon: match ($tone) {
                'success' => 'check_circle',
                'error' => 'error_outline',
                default => 'info_outline',
            },
            mailEnabled: $config->isMailEnabled(),
            userGroups: ConfigOptions::from($get('userGroups')),
            masterPasswordLabel: $ui->label(__('Master password'), 'Master Password'),
            temporaryPasswordLabel: $ui->label(__('Temporary password'), 'Temporary Password'),
            backAction: $backAction,
        );
    }

    public function import(Html $backAction): ImportViewModel
    {
        $get = $this->renderer->get(...);
        $ui = $this->labels;

        return new ImportViewModel(
            users: ConfigOptions::from($get('users')),
            userGroups: ConfigOptions::from($get('userGroups')),
            defaultUserLabel: $ui->label(__('Default user'), 'Default User'),
            defaultGroupLabel: $ui->label(__('Default group'), 'Default Group'),
            importPasswordLabel: $ui->label(__('Import password'), 'Import Password'),
            masterPasswordLabel: $ui->label(__('Master password'), 'Master Password'),
            backAction: $backAction,
        );
    }
}
