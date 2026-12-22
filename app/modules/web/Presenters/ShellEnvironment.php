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

namespace SP\Modules\Web\Presenters;

use Exception;
use Klein\Request;
use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Core\Crypt\CryptPKI;
use SP\Domain\Auth\Providers\Browser\BrowserAuthService;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\File\Ports\FileSystemService;
use SP\Domain\Import\Ports\ImportStrategyService;
use SP\Domain\Plugin\Ports\PluginManagerService;
use SP\Domain\User\Models\UserPreferences;
use SP\Modules\Web\ShellSession;

use function SP\processException;

readonly class ShellEnvironment
{
    public function __construct(
        private SessionContext $session,
        private ShellSession $shellSession,
        private ConfigDataInterface $configData,
        private UriContextInterface $uriContext,
        private Request $request,
        private BrowserAuthService $browser,
        private PluginManagerService $pluginManagerService,
        private PathsContext $pathsContext,
        private FileSystemService $fileSystem
    ) {
    }

    /** @return array<string, mixed> */
    public function data(string $publicKey): array
    {
        $loggedIn = $this->shellSession->allowed() && $this->session->isLoggedIn();
        $checkStatus = $loggedIn && $this->session->getAuthCompleted()
                       && ($this->session->getUserData()->isAdminApp
                           || $this->configData->isDemoEnabled());

        return [
            'lang' => $this->getJsLang(),
            'locale' => $this->session->getLocale() ?: $this->configData->getSiteLang() ?: 'en_US',
            'app_root' => $this->uriContext->getWebUri(),
            'max_file_size' => $this->configData->getFilesAllowedSize(),
            'check_updates' => $checkStatus && $this->configData->isCheckUpdates(),
            'check_notices' => $checkStatus && $this->configData->isCheckNotices(),
            'check_notifications' => $loggedIn
                && ($this->session->getUserData()->preferences ?? new UserPreferences())->isCheckNotifications(),
            'timezone' => date_default_timezone_get(),
            'debug' => (defined('DEBUG') && DEBUG) || $this->configData->isDebug(),
            'cookies_enabled' => $this->getCookiesEnabled(),
            'plugins' => $this->getPlugins(),
            'loggedin' => $loggedIn,
            'authbasic_autologin' => $this->getAuthBasicAutologinEnabled(),
            'pki_key' => $publicKey,
            'pki_max_size' => CryptPKI::getMaxDataSize(),
            'import_allowed_mime' => ImportStrategyService::ALLOWED_MIME,
            'files_allowed_mime' => $this->configData->getFilesAllowedMime(),
            'session_timeout' => $this->configData->getSessionTimeout(),
            'csrf' => $loggedIn ? $this->session->getCSRF() : null,
        ];
    }

    /** @return array<int, string> */
    private function getJsLang(): array
    {
        return $this->fileSystem->requireFile(
            $this->fileSystem->buildPath($this->pathsContext[Path::RESOURCES], 'strings.js.inc')
        );
    }

    /**
     * @return bool
     */
    private function getCookiesEnabled(): bool
    {
        return $this->request->cookies()->get(session_name()) !== null;
    }

    /** @return list<mixed> */
    private function getPlugins(): array
    {
        try {
            return array_values(array_map(
                static fn(\JsonSerializable $plugin) => $plugin->jsonSerialize(),
                $this->pluginManagerService->getEnabled()
            ));
        } catch (Exception $e) {
            processException($e);
        }

        return [];
    }

    /**
     * @return bool
     */
    private function getAuthBasicAutologinEnabled(): bool
    {
        return $this->browser->getServerAuthUser() !== null && $this->configData->isAuthBasicAutoLoginEnabled();
    }
}
