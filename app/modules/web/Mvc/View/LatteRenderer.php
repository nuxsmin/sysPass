<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View;

use Latte\Engine;
use Latte\Runtime\Html;
use SP\Domain\Common\Adapters\Date;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\Exceptions\FileNotFoundException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\DataGridTab;
use SP\Modules\Web\Presenters\Helpers\NotificationDescription;
use SP\Modules\Web\Presenters\Helpers\NotificationMetadata;

use function SP\__;

/** Projects presenter inputs onto each Latte template's public contract. */
final readonly class LatteRenderer
{
    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $contentTemplates
     */
    public function __construct(
        private Engine $engine,
        private ThemeInterface $theme,
        private ThemeIconsInterface $icons,
        private array $values,
        private array $contentTemplates,
    ) {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }

    /** @param array<string, string> $templates */
    public function renderSelection(array $templates): Html
    {
        $parts = $this->parts($templates);

        return count($parts) === 1 ? $parts[0] : new Html(implode('', $parts));
    }

    private function partial(string $name): Html
    {
        return $this->render('_partials', $name);
    }

    /**
     * @param array<string, string> $templates
     * @return list<Html>
     */
    private function parts(array $templates): array
    {
        $parts = [];
        foreach ($templates as $name => $base) {
            $parts[] = $this->render($base, $name);
        }

        return $parts;
    }

    public function render(string $base, string $name): Html
    {
        $get = $this->get(...);
        $model = match ($base . '/' . $name . '.latte') {
            'configManager/general.latte' => new ConfigManager\GeneralViewModel(
                $this->render('configManager', 'general-site'),
                $this->render('configManager', 'general-events'),
                $this->render('configManager', 'general-proxy'),
                $this->render('configManager', 'general-auth'),
            ),
            'configManager/general-site.latte' => $this->generalViews()->site(),
            'configManager/general-events.latte' => $this->generalViews()->events(),
            'configManager/general-proxy.latte' => $this->generalViews()->proxy(),
            'configManager/general-auth.latte' => $this->generalViews()->auth(),
            'configManager/mail.latte' => $this->generalViews()->mail(),
            'configManager/wiki.latte' => $this->generalViews()->wiki(),
            'configManager/info.latte' => $this->generalViews()->info($this->backAction()),
            'grid/grid.latte' => $this->grid($get('data'), 0),
            'grid/table.latte' => $this->table($get('data'), $get('data')->getId() === 'tblEventLog'),
            'grid/pager.latte' => Grid\PagerViewModel::fromGrid($get('data')),
            'grid/search-help.latte' => new Grid\SearchHelpViewModel('account-search-help'),
            'eventlog/index.latte' => new Eventlog\IndexViewModel($this->render('grid', 'grid')),
            'notification/index.latte' => new Notification\IndexViewModel($this->render('grid', 'grid')),
            'notification/notification.latte' => $this->notification(),
            'plugin/index.latte' => new Plugin\IndexViewModel($this->render('grid', 'grid')),
            'plugin/plugin.latte' => $this->plugin(),
            'usersettings/general.latte' => $this->preferences(),
            '_partials/appearance-options.latte' => new Partials\AppearanceOptionsViewModel($get('themeMode')),
            'usersettings/security.latte' => $this->security(),
            'usersettings/recovery-notice.latte' => new UserSettings\RecoveryNoticeViewModel(),
            'itemshow/category.latte' => $this->itemDialogs()->category(),
            'itemshow/client.latte' => $this->itemDialogs()->client(),
            'itemshow/tag.latte' => $this->itemDialogs()->tag(),
            'itemshow/custom_field.latte' => $this->itemDialogs()->customField(),
            'itemshow/account_bulkedit.latte' => $this->itemDialogs()->accountBulkedit(),
            'itemshow/auth_token.latte' => $this->itemDialogs()->authToken(),
            'itemshow/item_preset.latte' => $this->itemDialogs()->itemPreset(),
            'itemshow/item_preset-private.latte' => $this->itemDialogs()->itemPresetPrivate(),
            'itemshow/item_preset-permission.latte' => $this->itemDialogs()->itemPresetPermission(),
            'itemshow/item_preset-session_timeout.latte' => $this->itemDialogs()->itemPresetSessionTimeout(),
            'itemshow/item_preset-password.latte' => $this->itemDialogs()->itemPresetPassword(),
            'itemshow/file.latte' => new Itemshow\FileViewModel(
                (string)$get('fileData')->name,
                (string)$get('fileData')->type,
                (bool)$get('isImage'),
                $get('isImage') ? trim((string)$get('data')) : (string)$get('data'),
            ),
            'itemshow/results.latte' => new Itemshow\ResultsViewModel((string)$get('header')),
            'itemshow/user.latte' => $this->userDialogs()->user(),
            'itemshow/user_pass.latte' => $this->userDialogs()->password(),
            'itemshow/user_group.latte' => $this->userDialogs()->group(),
            'itemshow/user_profile.latte' => $this->userDialogs()->profile(),
            'login/index.latte' => new Login\IndexViewModel(
                $this->partial('auth-brand'),
                $get('sessionEndNotice')?->value,
                (bool)$get('loggedOut'),
                htmlspecialchars_decode((string)$get('from'), ENT_NOQUOTES),
                (string)$get('from_hash'),
                (bool)$get('mailEnabled'),
                (bool)$get('updated'),
                (bool)$get('isDemo'),
            ),
            'login/recovery.latte' => $this->recovery(),
            'login/recovery-credentials.latte' => new Login\RecoveryCredentialsViewModel(
                !empty($get('totpData')['primaryRequired']),
                !empty($get('totpData')['unlockRequired']),
            ),
            'userPassReset/request.latte' => new UserPassReset\RequestViewModel($this->partial('auth-brand')),
            'userPassReset/reset.latte' => new UserPassReset\ResetViewModel(
                $this->partial('auth-brand'),
                (string)$get('hash'),
            ),
            '_partials/auth-brand.latte' => new Partials\AuthBrandViewModel(
                (string)$get('logo_stacked_primary'),
                (string)$get('logo_stacked_reversed'),
                (string)$get('app_name'),
            ),
            '_partials/recovery-codes.latte' => new Partials\RecoveryCodesViewModel(
                array_map('strval', array_values($get('totpData')['codes'] ?? [])),
                !isset($get('totpData')['codes']),
            ),
            '_layouts/main.latte' => $this->mainViewModel(),
            '_partials/fixed-header.latte' => $this->header(),
            '_partials/footer.latte' => new Partials\FooterViewModel(
                $get('loadApp') === true && $get('ctx_userName'),
                htmlspecialchars_decode((string)$get('ctx_userName'), ENT_NOQUOTES),
                htmlspecialchars_decode((string)$get('ctx_userGroup'), ENT_NOQUOTES),
                $get('ctx_userType')?->getIcon(),
                $get('ctx_userType')?->getTitle(),
                (bool)$get('httpsEnabled'),
                in_array($get('page'), ['login', 'logout'], true),
                defined('DEBUG') && DEBUG,
                (bool)$get('isDemo'),
                (string)$get('app_website_url'),
                (string)$get('app_name'),
                (string)$get('app_version'),
            ),
            '_partials/totp-disable-dialog.latte' => new Partials\TotpDisableDialogViewModel(),
            '_partials/error-list.latte' => $this->errorList(),
            '_partials/error.latte' => new Partials\ErrorViewModel(
                (bool)$get('accessDeniedPage'),
                (bool)$get('skipBackButton'),
                (string)$this->icons->getIconByName('back')->getIcon(),
                $get('accessDeniedPage') ? null : $this->partial('error-list'),
            ),
            '_partials/error-full.latte' => new Partials\ErrorFullViewModel($this->partial('error')),
            '_partials/no_records_found.latte' => new Partials\NoRecordsFoundViewModel((string)$get('message')),
            'error/error.latte' => new Error\ErrorViewModel(),
            'error/error-maintenance.latte' => new Error\ErrorMaintenanceViewModel(),
            'error/error-database.latte' => new Error\ErrorDatabaseViewModel(
                $this->partial('error-list'),
                (string)$this->icons->getIconByName('back')->getIcon(),
                (string)$this->icons->getIconByName('play')->getIcon(),
                $get('isInstalled') === false,
            ),
            'common/aux-customfields.latte' => Common\AuxCustomfieldsViewModel::fromItems(
                $get('customFields', []),
                (bool)$get('isView'),
                (bool)$get('readonly'),
                (bool)$get('showViewCustomPass'),
            ),
            'main/update.latte' => new Main\UpdateViewModel(
                (int)$get('numNotices'),
                (string)$get('noticesTitle'),
                (bool)$get('hasUpdates'),
                (string)$get('url'),
                (string)$get('title'),
                (string)$get('description'),
                $get('updateStatus'),
            ),
            'main/upgrade.latte' => $this->upgrade(),
            'common/debug.latte' => new Common\DebugViewModel(
                (string)$get('time'),
                (int)$get('memInit'),
                (int)$get('memEnd'),
            ),
            'common/datatabs.latte' => new Common\DatatabsViewModel($this->render('common', 'tab-set')),
            'common/tab-set.latte' => $this->tabSet(),
            'common/errorfancy.latte' => new Common\ErrorfancyViewModel($this->partial('error-list')),
            'itemshow/public_link.latte' => $this->publicLink(),
            'account/account-link.latte' => $this->accountLink(),
            'account/search-page.latte' => new Account\SearchPageViewModel(
                $this->render('account', 'search-searchbox'),
                $this->render('account', 'search-index'),
            ),
            'account/search-searchbox.latte' => $this->accountViews()->searchBox(),
            'account/search-index.latte' => $this->accountViews()->searchIndex(),
            'account/search-header.latte' => Account\SearchHeaderViewModel::fromGrid($get('data')),
            'account/search-rows.latte' => Account\SearchRowsViewModel::fromGrid(
                $get('data'),
                $this->icons,
                (string)$get('viewAccountRoute'),
                (string)$get('favoriteRouteOn'),
                (string)$get('favoriteRouteOff'),
                (string)$get('wikiFilter'),
                (string)$get('wikiPageUrl'),
            ),
            'account/account.latte' => $this->accountViews()->account(),
            'account/account-history.latte' => $this->accountViews()->history(),
            'account/account-permissions.latte' => $this->accountViews()->permissions(),
            'account/actions.latte' => $this->accountViews()->actions(),
            'account/details.latte' => $this->accountViews()->details(),
            'account/files.latte' => $this->accountViews()->files(),
            'account/files-list.latte' => $this->accountViews()->filesList(),
            'account/linkedAccounts.latte' => $this->accountViews()->linkedAccounts(),
            'account/account-request.latte' => $this->accountViews()->request(),
            'account/account-editpass.latte' => $this->accountViews()->editPass(),
            'account/viewpass.latte' => $this->accountViews()->viewPass(),
            'wiki/wikipage.latte' => $this->wikiPage(),
            'install/index.latte' => $this->installer(),
            'upgrade/index.latte' => new Upgrade\IndexViewModel(
                (string)$this->icons->getIconByName('warning')->getIcon(),
                (string)$this->icons->getIconByName('play')->getIcon(),
            ),
            'configManager/accounts.latte' => $this->configViews()->accounts(
                $this->backAction('btnBack-accounts'),
                $get('showWiki') ? $this->render('configManager', 'wiki') : null,
            ),
            'configManager/ldap.latte' => $this->configViews()->ldap(
                $this->backAction('btnBack-ldap'),
            ),
            'configManager/backup.latte' => $this->configViews()->backup(
                $this->backAction('btnBack-backup'),
            ),
            'configManager/encryption.latte' => $this->configViews()->encryption(
                $this->backAction('btnBack-encryption'),
            ),
            'configManager/import.latte' => $this->configViews()->import(
                $this->backAction('btnBack-import'),
            ),
            default => throw FileNotFoundException::warning(
                sprintf(__('Unable to retrieve "%s" template: %s'), $base, $name)
            ),
        };

        return $this->component($name, $model, $base);
    }

    private function upgrade(): Main\UpgradeViewModel
    {
        $get = $this->get(...);
        $version = (string)$get('version');
        $constraints = Version::checkVersion($version, '130.16011001') ? $get('constraints', []) : [];
        $fields = [];
        if ($constraints) {
            $check = $get('checkConstraints');
            if ($check->accounts_user > 0 || $check->accounts_useredit > 0
                || $check->accountshistory_user > 0 || $check->accountshistory_useredit > 0
            ) {
                $fields['userid'] = 'Enter a valid user ID for the accounts';
            }
            if ($check->accounts_category > 0 || $check->accountshistory_category > 0) {
                $fields['categoryid'] = 'Enter a valid category ID for the accounts';
            }
            if ($check->accounts_customer > 0 || $check->accountshistory_customer > 0) {
                $fields['customerid'] = 'Enter a valid client ID for the accounts';
            }
            if ($check->users_group > 0 || $check->accounts_group > 0 || $check->accountshistory_group > 0) {
                $fields['groupid'] = 'Enter a valid group ID for the users';
            }
            if ($check->users_profile > 0) {
                $fields['profileid'] = 'Enter a valid profile ID for the users';
            }
        }

        return new Main\UpgradeViewModel(
            (string)$get('upgradeVersion'),
            (string)$get('type'),
            $version,
            (string)$get('action'),
            array_map('strval', array_values($constraints)),
            $fields,
            Version::checkVersion($version, '210.17022601'),
            (int)$get('numAccounts'),
            (string)$get('taskId'),
            (string)$this->icons->getIconByName('warning')->getClass(),
            (string)$this->icons->getIconByName('warning')->getIcon(),
            (string)$this->icons->getIconByName('play')->getIcon(),
        );
    }

    private function publicLink(): Itemshow\PublicLinkViewModel
    {
        $get = $this->get(...);
        $view = (bool)$get('isView');
        $accounts = [];
        foreach ($get('accounts') as $account) {
            $accounts[] = [
                'id' => $account->getId(),
                'selected' => $account->isSelected(),
                'label' => sprintf('%s (%s)', $account->getName(), $account->getItemProperty('clientName')),
            ];
        }

        $link = $get('publicLink');
        $details = [];
        $usage = null;
        if ($view) {
            $details = [
                'created' => $link->getDateAdd() ? date('Y-m-d H:i:s', $link->getDateAdd()) : '-',
                'expires' => $link->getDateExpire() ? date('Y-m-d H:i:s', $link->getDateExpire()) : '-',
                'user' => (string)$link->getUserLogin(),
                'visits' => ($link->getCountViews() ?? '—') . ' / ' . ($link->getMaxCountViews() ?? '—'),
                'total' => (string)($link->getTotalCountViews() ?? '—'),
                'hash' => (string)$link->getHash(),
            ];
            if (is_array($get('usageInfo'))) {
                $usage = [];
                foreach ($get('usageInfo') as $entry) {
                    $who = $get('isDemo') ? '*.*.*.*' : $entry['who'];
                    $usage[] = $who . ' - ' . date('Y-m-d H:i', (int)$entry['time']);
                }
            }
        }
        $save = $this->icons->getIconByName('save');

        return new Itemshow\PublicLinkViewModel(
            (string)$get('header'),
            $view,
            (string)$get('route'),
            $accounts,
            $view && $link->isNotify(),
            $details,
            $view ? (string)$get('publicLinkURL') : '',
            $usage,
            (string)$save->getClassButton(),
            (string)$save->getTitle(),
            (string)$save->getIcon(),
        );
    }

    private function accountViews(): Account\AccountViewFactory
    {
        return new Account\AccountViewFactory($this->icons, $this);
    }

    private function accountLink(): Account\AccountLinkViewModel
    {
        $account = $this->get('accountData');
        $title = $this->get('title');
        $useImage = $this->get('useImage');

        return new Account\AccountLinkViewModel(
            (string)$title['icon'],
            (string)$title['name'],
            $account->getId(),
            [
                'name' => $account->getName(),
                'client' => (string)$account->getClientName(),
                'category' => (string)$account->getCategoryName(),
                'url' => $account->getUrl(),
                'login' => $account->getLogin(),
            ],
            $account->getNotes(),
            $useImage ? null : $account->getPass(),
            $useImage ? (string)$this->get('accountPassImage') : null,
        );
    }

    private function wikiPage(): Wiki\WikipageViewModel
    {
        $get = $this->get(...);
        $header = $get('header');
        $data = $get('pageData');
        $info = $get('pageInfo');
        $base = (string)$get('wikiUrlBase');
        $results = [];
        foreach ($get('pageSearch', []) as $result) {
            $id = (string)$result['id'];
            $results[] = ['id' => $id, 'url' => $base . '/' . $id];
        }

        return new Wiki\WikipageViewModel(
            is_array($header) ? (string)($header[0] ?? '') : '',
            is_array($data) ? (string)($data[0] ?? '') : '',
            (string)$get('pageName'),
            $results,
            $info ? [
                'name' => (string)$info['name'],
                'url' => $base . $info['name'],
                'date' => (string)$info['lastModified'],
                'author' => (string)$info['author'],
            ] : null,
        );
    }

    private function installer(): Install\IndexViewModel
    {
        $languages = [];
        foreach ($this->get('langs', []) as $language) {
            $languages[] = [
                'id' => (string)$language->getId(),
                'name' => $language->getName(),
                'selected' => $language->isSelected(),
            ];
        }

        return new Install\IndexViewModel(
            (string)$this->get('app_version'),
            $this->partial('error-list'),
            $languages,
            (string)$this->icons->getIconByName('play')->getIcon(),
        );
    }

    private function configViews(): ConfigManager\ConfigViewFactory
    {
        return new ConfigManager\ConfigViewFactory(
            $this,
            $this->get('configData'),
            $this->get('ui'),
        );
    }

    private function backAction(?string $id = null): Html
    {
        return $this->component(
            'back-action',
            new ConfigManager\BackActionViewModel((string)$this->icons->getIconByName('back')->getIcon(), $id),
            'configManager',
        );
    }

    private function tabSet(): Common\TabSetViewModel
    {
        $get = $this->get(...);
        $tabs = $get('tabs', []);
        $active = $get('activeTab');
        $active = $active !== null && isset($tabs[$active]) ? $active : array_key_first($tabs);
        $route = (string)$get('tabsRoute');
        $grid = reset($tabs) instanceof DataGridTab;
        $class = match (true) {
            $grid => ' sp-management-tabs',
            in_array($route, ['configManager/index', 'userSettingsManager/index'], true) => ' sp-config-tabs',
            default => '',
        };
        $label = $get('tabsLabel') ?? match ($route) {
            'accessManager/index' => 'Access Management',
            'itemManager/index' => 'Item Management',
            'securityManager/index' => 'Security',
            'configManager/index' => 'Configuration',
            default => 'Settings',
        };

        $panels = [];
        foreach ($tabs as $index => $tab) {
            $panels[$index] = [
                'title' => $tab->getTitle(),
                'active' => $index === $active,
                'content' => $tab instanceof DataGridTab
                    ? $this->component('grid', $this->grid($tab, $index))
                    : $tab->render(),
            ];
        }
        return new Common\TabSetViewModel(
            'tabs-' . bin2hex(random_bytes(8)), $class, $label, $route, $grid, $panels, (bool)$get('settingsView')
        );
    }

    private function errorList(): Partials\ErrorListViewModel
    {
        $errors = [];
        foreach ($this->get('errors', []) as $error) {
            if (!is_array($error)) {
                continue;
            }

            [$kind, $icon] = match ($error['type']) {
                SPException::CRITICAL => ['critical', $this->icons->getIconByName('critical')],
                SPException::WARNING => ['warning', $this->icons->getIconByName('warning')],
                default => ['ok', $this->icons->getIconByName('info')],
            };
            $errors[] = [
                'kind' => $kind,
                'icon' => (string)$icon->getIcon(),
                'class' => (string)$icon->getClass(),
                'description' => (string)$error['description'],
                'hint' => (string)($error['hint'] ?? ''),
            ];
        }
        return new Partials\ErrorListViewModel($errors);
    }

    private function header(): Partials\FixedHeaderViewModel
    {
        $get = $this->get(...);
        $menu = $get('useMenu') && $get('loggedIn');
        $actions = [];
        if ($menu) {
            foreach ($get('actions', []) as $action) {
                $data = $action->getData();
                $actions[] = [
                    'id' => (string)$action->getId(),
                    'title' => (string)$action->getTitle(),
                    'icon' => (string)$action->getIcon()->getIcon(),
                    'route' => (string)$data['route'],
                    'view' => (string)$data['view'],
                    'reset' => (int)$data['historyReset'],
                ];
            }
        }

        return new Partials\FixedHeaderViewModel(
            homeRoute: (string)$get('homeRoute'),
            wideLogo: (string)$get('logo_horizontal_reversed'),
            compactLogo: (string)$get('logo_symbol_reversed'),
            showMenu: $menu,
            actions: $actions,
            showPassIcon: (bool)$get('showPassIcon'),
            userId: (int)$get('ctx_userId'),
            userName: htmlspecialchars_decode((string)$get('ctx_userName'), ENT_NOQUOTES),
            userGroup: htmlspecialchars_decode((string)$get('ctx_userGroup'), ENT_NOQUOTES),
            userIcon: $get('ctx_userType')?->getIcon(),
            userTitle: $get('ctx_userType')?->getTitle(),
            appName: (string)$get('app_name'),
            appVersion: (string)$get('app_version'),
            httpsEnabled: (bool)$get('httpsEnabled'),
            isDemo: (bool)$get('isDemo'),
            recoveryNotice: $get('signedInWithRecoveryCode') ? $this->render('usersettings', 'recovery-notice') : null,
            contentPage: (string)$get('contentPage'),
            content: $this->parts($this->contentTemplates),
        );
    }

    private function recovery(): Login\RecoveryViewModel
    {
        $get = $this->get(...);
        $route = (string)$get('totpRoute');
        $data = $get('totpData', []);
        $error = $get('totpError');
        $qr = $get('totpQr');
        $recovery = $route === 'login/recovery';
        $enrollFlow = !empty($data['enrollFlow']);
        $hasActions = isset($data['actions']);
        $csrf = $qr !== null || ($error === null && !$recovery && $hasActions) ? $get('totpCsrf') : null;

        return new Login\RecoveryViewModel(
            brand: $this->partial('auth-brand'),
            route: $route,
            challenge: $route === 'login/challenge',
            recovery: $recovery,
            enrollment: $route === 'login/enrollment' || $enrollFlow,
            hasActions: $hasActions,
            error: $error,
            codes: $error === null && isset($data['codes']) ? $this->partial('recovery-codes') : null,
            qr: $qr,
            csrf: $csrf,
            action: match (true) {
                $qr !== null => $enrollFlow ? 'enroll-confirm' : 'confirm',
                $route === 'login/enrollment' => 'start',
                default => null,
            },
            credentials: $csrf !== null && !$recovery ? $this->render('login', 'recovery-credentials') : null,
        );
    }

    private function component(string $name, object $model, string $base = 'grid'): Html
    {
        $file = $this->theme->getViewsPath() . '/' . $base . '/' . $name . '.latte';
        if (!is_readable($file)) {
            throw FileNotFoundException::warning(sprintf(__('Unable to retrieve "%s" template: %s'), $file, $name));
        }

        return new Html($this->engine->renderToString($file, $model));
    }

    private function grid(DataGridInterface $grid, int $index): Grid\GridViewModel
    {
        return Grid\GridViewModel::fromGrid(
            $grid,
            $index,
            $this->icons,
            $this->component('table', $this->table($grid, false)),
            fn(): Html => $this->component('search-help', new Grid\SearchHelpViewModel('account-grid-search-help-' . $index)),
        );
    }

    private function table(DataGridInterface $grid, bool $simple): Grid\TableViewModel
    {
        return Grid\TableViewModel::fromGrid(
            $grid,
            $this->component('pager', Grid\PagerViewModel::fromGrid($grid)),
            $simple,
            (bool)$this->get('notificationEmpty'),
            (bool)$this->get('notificationFiltered'),
        );
    }

    private function itemDialogs(): Itemshow\ItemDialogFactory
    {
        return new Itemshow\ItemDialogFactory($this->icons, $this);
    }

    private function userDialogs(): Itemshow\UserDialogFactory
    {
        return new Itemshow\UserDialogFactory($this->icons, $this);
    }

    private function plugin(): Plugin\PluginViewModel
    {
        $get = $this->get(...);
        $info = $get('pluginInfo');

        return new Plugin\PluginViewModel(
            (string)$get('header'),
            (string)($info ? $info->getName() : $get('plugin')->getName()),
            (bool)$info,
            $info ? implode('.', $info->getVersion()) : '',
            $info ? implode('.', $info->getCompatibleVersion()) : '',
            $info ? (string)$info->getAuthor() : '',
            $info ? array_map('strval', array_values($info->getEvents())) : [],
        );
    }

    private function notification(): Notification\NotificationViewModel
    {
        $get = $this->get(...);
        $item = $get('notification');
        $view = (bool)$get('isView');
        $admin = !$view && $get('ctx_userIsAdminApp');
        $save = $this->icons->getIconByName('save');

        return new Notification\NotificationViewModel(
            (string)$get('header'),
            $view,
            (string)$get('route'),
            (string)$get('nextAction'),
            NotificationMetadata::text($item->getType()),
            NotificationMetadata::text($item->getComponent()),
            $view ? (string)Date::getDateFromUnix($item->getDate()) : '',
            NotificationDescription::text($item->getDescription()),
            $admin,
            $admin ? $this->selectOptions('users') : [],
            $admin && $item->isSticky(),
            $admin && $item->isOnlyAdmin(),
            $item->isChecked(),
            $save instanceof FontIcon ? $save->getClassButton() : (string)$save->getClass(),
            (string)$save->getTitle(),
        );
    }

    /** @return list<array{id: int|string, name: string, selected: bool}> */
    private function selectOptions(string $key): array
    {
        $options = [];
        foreach ($this->get($key, []) as $item) {
            $options[] = ['id' => $item->getId(), 'name' => $item->getName(), 'selected' => $item->isSelected()];
        }
        return $options;
    }

    private function preferences(): UserSettings\GeneralViewModel
    {
        $preferences = $this->get('userPreferences');
        $back = $this->icons->getIconByName('back');
        $save = $this->icons->getIconByName('save');

        return new UserSettings\GeneralViewModel(
            (string)$this->get('route'),
            $this->selectOptions('langs'),
            $this->selectOptions('themes'),
            $this->partial('appearance-options'),
            $preferences->getResultsPerPage(),
            $preferences->isAccountLink(),
            $preferences->isSortViews(),
            $preferences->isTopNavbar(),
            $preferences->isOptionalActions(),
            $preferences->isResultsAsCards(),
            $preferences->isCheckNotifications(),
            $preferences->isShowAccountSearchFilters(),
            $back instanceof FontIcon ? $back->getClassButton() : (string)$back->getClass(),
            (string)$back->getIcon(),
            $save instanceof FontIcon ? $save->getClassButton() : (string)$save->getClass(),
            (string)$save->getTitle(),
            (string)$save->getIcon(),
        );
    }

    private function security(): UserSettings\SecurityViewModel
    {
        $options = $this->get('totpOptions');
        $active = !empty($options['activeEnrollment']);
        $activate = !empty($options['canActivate']) && !empty($options['enrollCsrf']);
        $enroll = !empty($options['canEnroll']) && !empty($options['enrollCsrf']);
        $regenerate = in_array('regenerate', $options['actions'], true) && !empty($options['regenerateCsrf']);
        $replace = in_array('start', $options['actions'], true);
        $actions = $enroll || $regenerate || $replace;

        return new UserSettings\SecurityViewModel(
            totpRetry: (bool)$this->get('totpRetry'),
            activeEnrollment: $active,
            mandatory: !empty($options['mandatory']),
            usedRecoveryCode: !empty($options['usedRecoveryCode']),
            canEnroll: $enroll,
            canReplace: $replace,
            enrollCsrf: $activate ? $options['enrollCsrf'] : null,
            managementCsrf: $actions ? $options[$enroll ? 'enrollCsrf' : 'csrf'] : null,
            disableCsrf: !empty($options['canDisable']) && !empty($options['disableCsrf'])
                ? $options['disableCsrf'] : null,
            regenerateCsrf: $regenerate ? $options['regenerateCsrf'] : null,
            activationFeedback: $activate ? $this->recoveryFeedback(true, enrollment: false, activation: true) : null,
            feedback: $actions || $active ? $this->recoveryFeedback($actions, $enroll) : null,
        );
    }

    private function recoveryFeedback(bool $showActions, bool $enrollment, bool $activation = false): Html
    {
        // Settings receives an empty list. Only a successful action supplies fresh codes.
        $codes = $showActions ? $this->component(
            'recovery-codes',
            new Partials\RecoveryCodesViewModel([], true),
            '_partials',
        ) : null;
        return $this->component(
            'recovery-feedback',
            new UserSettings\RecoveryFeedbackViewModel($showActions, $enrollment, $activation, $codes),
            'usersettings',
        );
    }

    private function generalViews(): ConfigManager\GeneralViewFactory
    {
        return new ConfigManager\GeneralViewFactory(
            $this,
            $this->get('configData'),
            $this->get('ui'),
        );
    }

    private function mainViewModel(): MainViewModel
    {
        $get = $this->get(...);
        $fixed = (bool)$get('useFixedHeader');
        $mode = (string)$get('themeMode');
        $colors = [];
        foreach ($get('themeColors', []) as $scheme => $color) {
            $media = $mode === 'auto' ? "(prefers-color-scheme: $scheme)" : ($mode === $scheme ? 'all' : 'not all');
            $colors[] = ['scheme' => (string)$scheme, 'color' => (string)$color, 'media' => $media];
        }

        return new MainViewModel(
            lang: (string)$get('lang'),
            title: $get('app_name') . ' :: ' . $get('app_desc'),
            page: (string)$get('page'),
            themeMode: $mode,
            themeColors: $colors,
            favicon: (string)$get('favicon_ico'),
            faviconSvg: (string)$get('favicon_svg'),
            touchIcon: (string)$get('apple_touch_icon'),
            manifest: (string)$get('manifest_url'),
            cssLinks: array_map('strval', array_values($get('cssLinks', []))),
            jsLinks: array_map('strval', array_values($get('jsLinks', []))),
            loggedIn: (bool)$get('loggedIn'),
            suppressScripts: (bool)$get('suppressScripts'),
            environment: $get('suppressScripts') ? [] : $get('environment', []),
            fixedMenu: $fixed && $get('useMenu') && $get('loggedIn'),
            upgraded: (int)$get('upgraded'),
            content: $fixed ? [$this->partial('fixed-header')] : $this->parts($this->contentTemplates),
            footer: $this->partial('footer'),
            dialog: $fixed ? $this->partial('totp-disable-dialog') : null,
        );
    }
}
