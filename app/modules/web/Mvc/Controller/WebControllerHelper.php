<?php

declare(strict_types=1);
/**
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

namespace SP\Modules\Web\Mvc\Controller;

use Klein\Klein;
use SP\Core\PhpExtensionChecker;
use SP\Domain\Auth\Providers\Browser\BrowserAuthService;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Bootstrap\RouteContextData;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Http\Ports\RequestService;
use SP\Modules\Web\Presenters\Helpers\LayoutHelper;
use SP\Modules\Web\Mvc\View\TemplateInterface;

/**
 * Class WebControllerHelper
 */
final readonly class WebControllerHelper
{
    public function __construct(
        private SimpleControllerHelper $simpleControllerHelper,
        private TemplateInterface      $template,
        private BrowserAuthService     $browser,
        private LayoutHelper           $layoutHelper
    ) {
    }

    /** Only the native download client polls for the completion cookie. */
    public static function signalFileDownload(RequestService $request, \Klein\Response $response): void
    {
        if (!$request->isAjax()) {
            $response->header('Set-Cookie', 'fileDownload=true; path=/');
        }
    }

    /** Preserve the session-timeout protocol for recovery requests from the shell. */
    public function recoverySessionExpired(): bool
    {
        return $this->getRequest()->isAjax() && !$this->getContext()->isLoggedIn();
    }

    public function getTheme(): ThemeInterface
    {
        return $this->simpleControllerHelper->getTheme();
    }

    public function getConfig(): ConfigFileService
    {
        return $this->simpleControllerHelper->getConfig();
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->simpleControllerHelper->getEventDispatcher();
    }

    public function getContext(): SessionContext
    {
        return $this->simpleControllerHelper->getContext();
    }

    public function getRouter(): Klein
    {
        return $this->simpleControllerHelper->getRouter();
    }

    public function getAcl(): AclInterface
    {
        return $this->simpleControllerHelper->getAcl();
    }

    public function getRequest(): RequestService
    {
        return $this->simpleControllerHelper->getRequest();
    }

    public function getExtensionChecker(): PhpExtensionChecker
    {
        return $this->simpleControllerHelper->getExtensionChecker();
    }

    public function getUriContext(): UriContextInterface
    {
        return $this->simpleControllerHelper->getUriContext();
    }

    public function getTemplate(): TemplateInterface
    {
        return $this->template;
    }

    public function getBrowser(): BrowserAuthService
    {
        return $this->browser;
    }

    public function getLayoutHelper(): LayoutHelper
    {
        return $this->layoutHelper;
    }

    public function getRouteContextData(): RouteContextData
    {
        return $this->simpleControllerHelper->getRouteContextData();
    }

    public function getHashService(): HashService
    {
        return $this->simpleControllerHelper->getHashService();
    }
}
