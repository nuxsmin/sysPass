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

namespace SP\Modules\Web\Presenters\Helpers;

use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\Event;
use SP\Core\Language;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Crypt\CryptPKIHandler;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\UI\AppearanceMode;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\Install\Ports\InstallerService;
use SP\Modules\Web\Html\DataGrid\Action\DataGridAction;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\ShellEnvironment;

use function SP\__;
use function SP\processException;

/**
 * Class LayoutHelper
 *
 * @package SP\Modules\Web\Presenters\Helpers
 */
final class LayoutHelper extends HelperBase
{
    private ThemeInterface  $theme;
    private CryptPKIHandler $cryptPKI;
    private bool            $loggedIn;

    public function __construct(
        ConfigFileService $config,
        Context $context,
        EventDispatcherInterface $eventDispatcher,
        TemplateInterface                    $template,
        RequestService  $request,
        ThemeInterface                       $theme,
        CryptPKIHandler $cryptPKI,
        private readonly UriContextInterface $uriContext,
        private readonly AclInterface        $acl,
        private readonly ShellEnvironment $environment
    ) {
        parent::__construct($config, $context, $eventDispatcher, $template, $request);

        $this->theme = $theme;
        $this->cryptPKI = $cryptPKI;
        $this->loggedIn = $this->context->isLoggedIn();

        $this->view->assign('loggedIn', $this->loggedIn);
    }

    /**
     * Sets a full layout page
     *
     * @param string $page Page/view name
     * @param AclInterface|null $acl
     *
     * @return LayoutHelper
     */
    public function getFullLayout(string $page, ?AclInterface $acl = null): LayoutHelper
    {
        $this->view->addTemplate('main', '_layouts');
        $this->view->assign('useFixedHeader', true);

        $this->setPage($page);
        $this->initBody();

        if ($this->loggedIn) {
            $this->getSessionBar();
        }

        if ($acl !== null) {
            $this->getMenu($acl);
        }

        return $this;
    }

    /**
     * Establecer la variable de página de la vista
     */
    public function setPage(string $page): void
    {
        $this->view->assign('page', $page);
    }

    /**
     * Inicializar las variables para la vista principal de la aplicación
     */
    public function initBody(): void
    {
        $baseUrl = rtrim($this->configData->getApplicationUrl() ?: $this->uriContext->getWebUri(), '/');
        $brandUrl = $baseUrl . '/public/images/brand';

        $this->view->assign('isInstalled', $this->configData->isInstalled());
        $this->view->assign('app_name', AppInfoInterface::APP_NAME);
        $this->view->assign('app_desc', AppInfoInterface::APP_DESC);
        $this->view->assign('app_website_url', AppInfoInterface::APP_WEBSITE_URL);
        $this->view->assign('app_blog_url', AppInfoInterface::APP_BLOG_URL);
        $this->view->assign('app_version', InstallerService::VERSION_TEXT);
        $this->view->assign('logo_horizontal_primary', $brandUrl . '/syspass-horizontal-primary.svg');
        $this->view->assign('logo_horizontal_reversed', $brandUrl . '/syspass-horizontal-reversed.svg');
        $this->view->assign('logo_stacked_primary', $brandUrl . '/syspass-stacked-primary.svg');
        $this->view->assign('logo_stacked_reversed', $brandUrl . '/syspass-stacked-reversed.svg?_v=2');
        $this->view->assign('logo_symbol_primary', $brandUrl . '/syspass-symbol-primary.svg');
        $this->view->assign('logo_symbol_reversed', $brandUrl . '/syspass-symbol-reversed.svg');
        $this->view->assign('favicon_svg', $brandUrl . '/favicon.svg');
        $this->view->assign('favicon_ico', $brandUrl . '/favicon.ico');
        $this->view->assign('apple_touch_icon', $brandUrl . '/icon-180.png');
        $this->view->assign('manifest_url', $baseUrl . '/public/manifest.webmanifest');
        $this->view->assign('httpsEnabled', $this->request->isHttps());
        $this->view->assign('homeRoute', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT));

        $this->loggedIn = $this->context->isLoggedIn();
        $authenticated = $this->loggedIn && $this->context->getAuthCompleted();
        $userThemeMode = $authenticated ? $this->context->getUserData()->preferences?->getThemeMode() : null;

        $this->view->assign('loggedIn', $this->loggedIn);
        $this->view->assign(
            'themeMode',
            AppearanceMode::resolve($userThemeMode, $this->configData->getSiteThemeMode(), $authenticated)->value
        );

        $resolvedLang = ($this->loggedIn ? Language::$userLang : Language::$globalLang)
            ?: Language::$globalLang
            ?: $this->context->getLocale()
            ?: $this->configData->getSiteLang()
            ?: 'en_US';

        $this->view->assign('lang', substr($resolvedLang, 0, 2));
        $this->view->assign('loadApp', $this->context->getAuthCompleted());

        $publicKey = '';
        try {
            $publicKey = $this->cryptPKI->getPublicKey();
            $this->context->setPublicKey($publicKey);
        } catch (SPException $e) {
            processException($e);
        }

        $this->view->assign('environment', $this->environment->data($publicKey));
        $themeInfo = $this->theme->getInfo();
        $this->view->assign('themeColors', $themeInfo['themeColors'] ?? []);
        $this->getResourcesLinks($themeInfo);
        $this->setResponseHeaders();
    }

    /**
     * Obtener los datos para la cabcera de la página
     */
    protected function getResourcesLinks(array $themeInfo): void
    {
        $version = Version::getVersionStringNormalized();
        $themeVersion = sha1($version . ':' . ($themeInfo['version'] ?? ''));
        $baseUrl = rtrim($this->configData->getApplicationUrl() ?? $this->uriContext->getWebUri(), '/')
                   . $this->uriContext->getSubUri();

        $jsUriApp = new Uri($baseUrl);
        $jsUriApp->addParams(['_r' => 'resource/js', '_v' => $themeVersion]);

        $this->view->append('jsLinks', $jsUriApp->getUriSigned($this->configData->getPasswordSalt()));

        $jsUriVendor = new Uri($baseUrl);
        $jsUriVendor->addParams(['_r' => 'resource/js', 'g' => 1, '_v' => $themeVersion]);

        $this->view->append('jsLinks', $jsUriVendor->getUriSigned($this->configData->getPasswordSalt()));

        if (isset($themeInfo['js'])) {
            $jsUriTheme = new Uri($baseUrl);
            $jsUriTheme->addParams(
                [
                    '_r' => 'resource/js',
                    '_v' => $themeVersion,
                    'b' => implode(DIRECTORY_SEPARATOR, [$this->theme->getPath(), 'js']),
                    'f' => implode(',', $themeInfo['js'])
                ]
            );

            $this->view->append('jsLinks', $jsUriTheme->getUriSigned($this->configData->getPasswordSalt()));
        }

        $userPreferences = $this->context->getUserData()->preferences;

        if ($this->loggedIn
            && $userPreferences
            && $userPreferences->getUserId() > 0
        ) {
            $resultsAsCards = $userPreferences->isResultsAsCards();
        } else {
            $resultsAsCards = $this->configData->isResultsAsCards();
        }

        $cssUriApp = new Uri($baseUrl);
        $cssUriApp->addParams(['_r' => 'resource/css', '_v' => sha1($version . $resultsAsCards)]);

        $this->view->append('cssLinks', $cssUriApp->getUriSigned($this->configData->getPasswordSalt()));

        if (isset($themeInfo['css'])) {
            $themeInfo['css'][] = $resultsAsCards
                ? 'search-card.min.css'
                : 'search-grid.min.css';

            if ($this->configData->isDokuwikiEnabled()) {
                $themeInfo['css'][] = 'styles-wiki.min.css';
            }

            $cssUriTheme = new Uri($baseUrl);
            $cssUriTheme->addParams(
                [
                    '_r' => 'resource/css',
                    '_v' => $themeVersion,
                    'b' => implode(DIRECTORY_SEPARATOR, [$this->theme->getPath(), 'css']),
                    'f' => implode(',', $themeInfo['css'])
                ]
            );

            $this->view->append('cssLinks', $cssUriTheme->getUriSigned($this->configData->getPasswordSalt()));
        }

        $this->eventDispatcher->notify('layout.resources.load', new Event($this->view));
    }

    /**
     * Establecer las cabeceras HTTP
     */
    private function setResponseHeaders(): void
    {
        // UTF8 Headers
        header('Content-Type: text/html; charset=UTF-8');

        // Cache Control
        header('Cache-Control: private, no-store');
        header('Pragma: no-cache');
    }

    /**
     * Obtener los datos para la mostrar la barra de sesión
     */
    public function getSessionBar(): void
    {
        $userType = null;

        $userDto = $this->context->getUserData();
        $icons = $this->theme->getIcons();

        if ($userDto->isAdminApp) {
            $userType = $icons->appAdmin();
        } elseif ($userDto->isAdminAcc) {
            $userType = $icons->accAdmin();
        }

        $this->view->assign('ctx_userType', $userType);
        $this->view->assign('ctx_userLogin', mb_strtoupper($userDto->login));
        $this->view->assign('ctx_userName', $userDto->name ?: mb_strtoupper($userDto->login));
        $this->view->assign('ctx_userGroup', $userDto->userGroupName);
        $this->view->assign('showPassIcon', !($this->configData->isLdapEnabled() && $userDto->isLdap));
    }

    /**
     * Obtener los datos para mostrar el menú de acciones
     *
     * @param AclInterface $acl
     */
    public function getMenu(AclInterface $acl): void
    {
        $icons = $this->theme->getIcons();
        $actions = [];

        $actionSearch = new DataGridAction();
        $actionSearch->setId(AclActionsInterface::ACCOUNT);
        $actionSearch->setTitle(__('Search'));
        $actionSearch->setIcon($icons->search());
        $actionSearch->setData([
                                   'historyReset' => 1,
                                   'view' => 'search',
                                   'route' => $this->acl->getRouteFor(AclActionsInterface::ACCOUNT),
                               ]);

        $actions[] = $actionSearch;

        if ($acl->checkUserAccess(AclActionsInterface::ACCOUNT_CREATE)) {
            $actionNewAccount = new DataGridAction();
            $actionNewAccount->setId(AclActionsInterface::ACCOUNT_CREATE);
            $actionNewAccount->setTitle(__('New Account'));
            $actionNewAccount->setIcon($icons->add());
            $actionNewAccount->setData([
                                           'historyReset' => 0,
                                           'view' => 'account',
                                           'route' => $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_CREATE),
                                       ]);

            $actions[] = $actionNewAccount;
        }

        if ($acl->checkUserAccess(AclActionsInterface::ACCESS_MANAGE)) {
            $actionAccessManager = new DataGridAction();
            $actionAccessManager->setId(AclActionsInterface::ACCESS_MANAGE);
            $actionAccessManager->setTitle($this->acl->getInfoFor(AclActionsInterface::ACCESS_MANAGE));
            $actionAccessManager->setIcon($icons->account());
            $actionAccessManager->setData([
                                              'historyReset' => 0,
                                              'view' => 'datatabs',
                                              'route' => $this->acl->getRouteFor(AclActionsInterface::ACCESS_MANAGE),
                                          ]);

            $actions[] = $actionAccessManager;
        }

        if ($acl->checkUserAccess(AclActionsInterface::ITEMS_MANAGE)) {
            $actionItemManager = new DataGridAction();
            $actionItemManager->setId(AclActionsInterface::ITEMS_MANAGE);
            $actionItemManager->setTitle($this->acl->getInfoFor(AclActionsInterface::ITEMS_MANAGE));
            $actionItemManager->setIcon($icons->group());
            $actionItemManager->setData([
                                            'historyReset' => 0,
                                            'view' => 'datatabs',
                                            'route' => $this->acl->getRouteFor(AclActionsInterface::ITEMS_MANAGE),
                                        ]);

            $actions[] = $actionItemManager;
        }

        if ($acl->checkUserAccess(AclActionsInterface::SECURITY_MANAGE)) {
            $actionSecurityManager = new DataGridAction();
            $actionSecurityManager->setId(AclActionsInterface::SECURITY_MANAGE);
            $actionSecurityManager->setTitle($this->acl->getInfoFor(AclActionsInterface::SECURITY_MANAGE));
            $actionSecurityManager->setIcon($icons->getIconByName('security'));
            $actionSecurityManager->setData([
                                                'historyReset' => 0,
                                                'view' => 'datatabs',
                                                'route' => $this->acl->getRouteFor(
                                                    AclActionsInterface::SECURITY_MANAGE
                                                ),
                                            ]);

            $actions[] = $actionSecurityManager;
        }

        if ($acl->checkUserAccess(AclActionsInterface::CONFIG)) {
            $actionConfigManager = new DataGridAction();
            $actionConfigManager->setId('config');
            $actionConfigManager->setTitle(__('Configuration'));
            $actionConfigManager->setIcon($icons->settings());
            $actionConfigManager->setData([
                                              'historyReset' => 1,
                                              'view' => 'config',
                                              'route' => $this->acl->getRouteFor(AclActionsInterface::CONFIG),
                                          ]);

            $actions[] = $actionConfigManager;
        }

        $this->view->assign('actions', $actions);
        $this->view->assign('useMenu', true);
    }

    /**
     * Sets a full layout page
     *
     * @param string $template
     * @param string $page Page/view name
     *
     * @return LayoutHelper
     */
    public function getPublicLayout(string $template, string $page = ''): LayoutHelper
    {
        $this->view->setLayout('main');
        $this->view->addContentTemplate($template);
        $this->view->assign('useFixedHeader', true);

        $this->setPage($page);
        $this->initBody();

        return $this;
    }

    /**
     * Sets a custom layout page
     *
     * @param string $template
     * @param string $page Page/view name
     *
     * @return LayoutHelper
     */
    public function getCustomLayout(string $template, string $page = ''): LayoutHelper
    {
        $this->view->setLayout('main');
        $this->view->addContentTemplate($template);

        $this->setPage($page);
        $this->initBody();

        return $this;
    }
}
