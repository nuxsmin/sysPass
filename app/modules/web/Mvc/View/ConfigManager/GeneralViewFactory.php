<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Http\Providers\Uri;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\LatteRenderer;

use function SP\__;

final readonly class GeneralViewFactory
{
    public function __construct(
        private LatteRenderer $renderer,
        private ConfigDataInterface $config,
        private ConfigKit $labels,
    ) {
    }

    public function site(): GeneralSiteViewModel
    {
        $config = $this->config;
        return new GeneralSiteViewModel(
            curlAvailable: (bool)$this->renderer->get('curlIsAvailable'),
            langs: ConfigOptions::from($this->renderer->get('langs')),
            themes: ConfigOptions::from($this->renderer->get('themes')),
            themeLabel: $this->labels->label(__('Visual theme'), 'Visual Theme'),
            themeMode: $config->getSiteThemeMode() ?? 'default',
            timeout: $config->getSessionTimeout(),
            applicationUrl: (string)$config->getApplicationUrl(),
            https: $config->isHttpsEnabled(),
            debug: $config->isDebug(),
            maintenance: $config->isMaintenance(),
            updates: $config->isCheckUpdates(),
            notices: $config->isCheckNotices(),
            encryptSession: $config->isEncryptSession(),
            encryptLabel: $this->labels->label(__('Encrypt session'), 'Encrypt Session'),
        );
    }

    public function auth(): GeneralAuthViewModel
    {
        $config = $this->config;
        $admin = (bool)$this->renderer->get('isAdminApp');
        $https = (bool)$this->renderer->get('totpPolicyHttps');
        $enrolled = (bool)$this->renderer->get('totpActorHasActiveEnrollment');
        return new GeneralAuthViewModel(
            admin: $admin,
            https: $https,
            enrolled: $enrolled,
            mandatory: (bool)$this->renderer->get('totpMandatory'),
            canManagePolicy: $admin && $https && $enrolled,
            basic: $config->isAuthBasicEnabled(),
            sso: $config->isAuthBasicAutoLoginEnabled(),
            domain: (string)$config->getAuthBasicDomain(),
            groupLabel: $this->labels->label(__('Default group'), 'Default Group'),
            profileLabel: $this->labels->label(__('Default profile'), 'Default Profile'),
            groups: ConfigOptions::from($this->renderer->get('userGroups'), $config->getSsoDefaultGroup()),
            profiles: ConfigOptions::from($this->renderer->get('userProfiles'), $config->getSsoDefaultProfile()),
            defaultDays: (int)ceil($config->getAuthTokenDefaultTime() / 86400),
            maxDays: (int)ceil($config->getAuthTokenMaxTime() / 86400),
        );
    }

    public function events(): GeneralEventsViewModel
    {
        $config = $this->config;
        return new GeneralEventsViewModel(
            log: $config->isLogEnabled(),
            logEvents: ConfigOptions::from($this->renderer->get('logEvents')),
            syslog: $config->isSyslogEnabled(),
            remote: $config->isSyslogRemoteEnabled(),
            syslogLabel: $this->labels->label(__('Enable syslog'), 'Enable Syslog'),
            remoteLabel: $this->labels->label(__('Enable remote syslog'), 'Enable Remote Syslog'),
            server: (string)$config->getSyslogServer(),
            port: $config->getSyslogPort(),
        );
    }

    public function proxy(): GeneralProxyViewModel
    {
        $config = $this->config;
        return new GeneralProxyViewModel(
            enabled: $config->isProxyEnabled(),
            proxyLabel: $this->labels->label(__('Use proxy'), 'Use Proxy'),
            server: (string)$config->getProxyServer(),
            port: $config->getProxyPort(),
            user: (string)$config->getProxyUser(),
            hasPassword: (bool)$config->getProxyPass(),
        );
    }

    public function mail(): MailViewModel
    {
        $config = $this->config;
        return new MailViewModel(
            enabled: $config->isMailEnabled(),
            requests: $config->isMailRequestsEnabled(),
            server: (string)$config->getMailServer(),
            port: $config->getMailPort(),
            securityOptions: $this->renderer->get('mailSecurity', []),
            security: (string)$config->getMailSecurity(),
            authLabel: $this->labels->label(__('Enable authentication'), 'Enable Authentication'),
            auth: $config->isMailAuthenabled(),
            user: (string)$config->getMailUser(),
            hasPassword: ($config->getMailPass() ?? '') !== '',
            sender: (string)$config->getMailFrom(),
            recipients: implode(',', $config->getMailRecipients() ?? []),
            mailEvents: ConfigOptions::from($this->renderer->get('mailEvents')),
        );
    }

    public function wiki(): WikiViewModel
    {
        return new WikiViewModel(
            enabled: $this->config->isWikiEnabled(),
            searchUrl: (string)$this->config->getWikiSearchurl(),
            pageUrl: (string)$this->config->getWikiPageurl(),
            filter: implode(',', $this->config->getWikiFilter()),
        );
    }

    public function info(Html $backAction, string $downloadIcon): InfoViewModel
    {
        $get = $this->renderer->get(...);
        $demo = (bool)$get('isDemo');
        $db = array_map('strval', $get('dbInfo'));
        $statistics = $db['SERVER_INFO'] ?? null;
        unset($db['SERVER_INFO']);
        $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        // Both downloads have historically been gated by log availability.
        $download = (bool)$get('downloadLog');
        $base = (string)$get('baseUrl');
        return new InfoViewModel(
            versionText: Version::VERSION_TEXT,
            version: Version::getVersionStringNormalized(),
            configVersion: (string)$this->config->getConfigVersion(),
            appVersion: $this->config->getAppVersion(),
            databaseVersion: $this->config->getDatabaseVersion(),
            dbInfo: $db,
            statistics: $statistics,
            dbName: $demo ? '***' : (string)$get('dbName'),
            phpVersion: PHP_VERSION,
            serverSoftware: $demo ? '***' : ($_SERVER['SERVER_SOFTWARE'] ?? ''),
            memory: (int)(memory_get_usage(true) / 1024),
            scriptOwner: $demo ? '***' : get_current_user(),
            downloadRate: (int)$get('downloadRate'),
            extensions: implode(', ', get_loaded_extensions()),
            missingExtensions: implode(', ', $get('missingExtensions', [])),
            opcache: isset($opcache['opcache_statistics']) ? array_map('strval', $opcache['opcache_statistics']) : null,
            locale: (string)$get('locale'),
            securedSession: (bool)$get('securedSession'),
            configBackupDate: (string)$get('configBackupDate'),
            downloadLog: $download,
            backupUrl: $download ? (new Uri($base))->addParam('r', 'configGeneral/downloadConfigBackup/json')->getUri() : '',
            logName: $download ? basename(LOG_FILE) : '',
            logUrl: $download ? (new Uri($base))->addParam('r', 'configGeneral/downloadLog')->getUri() : '',
            downloadIcon: $downloadIcon,
            backAction: $backAction,
        );
    }
}
