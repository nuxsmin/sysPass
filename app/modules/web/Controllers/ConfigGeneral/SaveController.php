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

namespace SP\Modules\Web\Controllers\ConfigGeneral;

use SP\Core\Context\Session;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Config\Dtos\ConfigInput;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedActionException;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Core\UI\AppearanceMode;
use SP\Domain\Http\Method;
use SP\Domain\Totp\Exceptions\TotpPolicyException;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand;
use SP\Domain\Totp\UseCases\UpdateTotpPolicyUseCase;
use SP\Modules\Web\Controllers\ConfigSaveControllerBase;
use SP\Modules\Web\Controllers\PeerAddress;
use SP\Modules\Web\Mvc\Controller\SimpleControllerHelper;

use function SP\__u;
use function SP\logger;

/**
 * Class SaveController
 *
 * @package SP\Modules\Web\Controllers
 */
final class SaveController extends ConfigSaveControllerBase
{
    public function __construct(
        SimpleControllerHelper $simpleControllerHelper,
        private readonly AppLockHandler $appLock,
        private readonly UpdateTotpPolicyUseCase $updateTotpPolicy,
    ) {
        parent::__construct($simpleControllerHelper);
    }


    /**
     * @throws SPException
     * @throws ValidationException
     */
    #[Action(ResponseType::JSON)]
    public function saveAction(): ActionResponse
    {
        $configData = $this->config->getConfigData();
        $updatesSiteThemeMode = $this->request->hasParam('site_theme_mode');
        $appearance = null;
        if ($updatesSiteThemeMode) {
            $mode = $this->request->getMethod() === Method::POST
                ? $this->request->getRequest()->paramsPost()->get('site_theme_mode')
                : null;
            $appearance = AppearanceMode::parse($mode);
            if ($mode !== 'default' && $appearance === null) {
                return ActionResponse::error(__u('Invalid appearance mode'));
            }

            $configData->setSiteThemeMode($appearance?->value);
        }

        $eventMessage = EventMessage::build();

        $this->handleGeneralConfig($configData);
        $this->handleEventsConfig($configData, $eventMessage);
        $this->handleProxyConfig($configData, $eventMessage);
        $this->handleAuthConfig($configData, $eventMessage);

        $policyEnabledTransition = $this->handleTotpPolicyUpdate($configData, $eventMessage);
        if ($policyEnabledTransition instanceof ActionResponse) {
            return $policyEnabledTransition;
        }

        $response = $this->saveConfig(
            $configData,
            $this->config,
            function () use ($eventMessage, $configData) {
                if ($configData->isMaintenance()) {
                    $this->appLock->lock($this->session->getUserData()->id, 'config');
                } elseif ($this->appLock->getLock() !== false) {
                    $this->appLock->unlock();
                }

                $this->eventDispatcher->notify('save.config.general', new Event($this, $eventMessage));
            }
        );

        if ($policyEnabledTransition === true) {
            if ($this->session instanceof Session) {
                try {
                    $this->session->invalidate();
                } catch (SPException) {
                }
            }

            if ($response->status !== ResponseStatus::OK) {
                logger('Mandatory TOTP policy committed, but saving configuration or exiting maintenance mode failed');

                return ActionResponse::error(
                    __u('Mandatory two-factor authentication was enabled, but saving configuration or exiting maintenance mode failed. Clear maintenance mode on the server before signing in again.'),
                    ['policyCommitted' => true, 'maintenanceExitFailed' => true],
                );
            }

            return ActionResponse::ok(__u('Configuration updated'), ['url' => 'index.php?r=login/index']);
        }

        if ($response->status === ResponseStatus::OK && $updatesSiteThemeMode) {
            $effectiveMode = AppearanceMode::resolve(
                $this->session->getUserData()->preferences?->getThemeMode(),
                $appearance?->value,
                authenticated: true,
            );

            return ActionResponse::ok(__u('Configuration updated'), ['themeMode' => $effectiveMode->value]);
        }

        return $response;
    }

    /**
     * @param EventMessage<mixed> $eventMessage
     * @return bool|ActionResponse True when mandatory TOTP was newly enabled, false when unchanged/disabled, or an ActionResponse on error.
     *
     * @throws UnauthorizedActionException
     * @throws ValidationException
     */
    private function handleTotpPolicyUpdate(ConfigDataInterface $configData, EventMessage $eventMessage): bool|ActionResponse
    {
        if ($configData->isDemoEnabled()) {
            return false;
        }

        $policyPresent = $this->request->analyzeString('totp_policy_present') === '1';
        $rawMandatory = $this->request->analyzeString('totp_mandatory_enabled');
        if (!$policyPresent && $rawMandatory === null) {
            return false;
        }

        $requestedMandatory = $this->request->analyzeBool('totp_mandatory_enabled', false);
        if ($this->request->isHttps() !== true) {
            throw new ValidationException(__u('HTTPS is required to change the mandatory authenticator policy'));
        }

        $userData = $this->session->getUserData();
        $maintenanceActive = $configData->isMaintenance()
            || $this->request->analyzeBool('maintenance_enabled', false);
        $actorSessionGeneration = $this->session instanceof Session ? $this->session->getTotpSessionGeneration() : null;
        $policySessionGeneration = $this->session instanceof Session
            ? $this->session->getTotpPolicySessionGeneration()
            : null;

        try {
            $result = $this->updateTotpPolicy->execute(new UpdateTotpPolicyCommand(
                actorId: $userData->id ?? 0,
                mandatory: $requestedMandatory,
                ipAddress: PeerAddress::fromRequest($this->request),
                actorSessionGeneration: $actorSessionGeneration,
                policySessionGeneration: $policySessionGeneration,
                actorIsAdminApp: $userData->isAdminApp === true,
                maintenanceActive: $maintenanceActive,
            ));
        } catch (TotpPolicyException $e) {
            if ($e->getCode() === TotpPolicyException::DENIED && $userData->isAdminApp !== true) {
                throw new UnauthorizedActionException();
            }
            if ($e->getCode() === TotpPolicyException::MAINTENANCE_ACTIVE) {
                throw new ValidationException($e->getMessage());
            }

            return ActionResponse::error($e->getMessage());
        }

        if (!$result->changed) {
            return false;
        }

        $eventMessage->addDescription(
            $result->policy->mandatory
                ? __u('Mandatory two-factor authentication enabled')
                : __u('Mandatory two-factor authentication disabled')
        );

        return $result->policy->mandatory;
    }

    private function handleGeneralConfig(ConfigDataInterface $configData): void
    {
        $siteLang = $this->request->analyzeString('site_lang');
        $siteTheme = $this->request->analyzeString('site_theme', 'material-blue');
        $sessionTimeout = $this->request->analyzeInt('session_timeout', 300);
        $applicationUrl = $this->request->analyzeString('app_url');
        $httpsEnabled = $this->request->analyzeBool('https_enabled', false);
        $debugEnabled = $this->request->analyzeBool('debug_enabled', false);
        $maintenanceEnabled = $this->request->analyzeBool('maintenance_enabled', false);
        $checkUpdatesEnabled = $this->request->analyzeBool('check_updates_enabled', false);
        $checkNoticesEnabled = $this->request->analyzeBool('check_notices_enabled', false);
        $encryptSessionEnabled = $this->request->analyzeBool('encrypt_session_enabled', false);

        $configData->setSiteLang($siteLang);
        $configData->setSiteTheme($siteTheme);
        $configData->setSessionTimeout($sessionTimeout);
        $configData->setApplicationUrl($applicationUrl);
        $configData->setHttpsEnabled($httpsEnabled);
        $configData->setDebug($debugEnabled);
        $configData->setMaintenance($maintenanceEnabled);
        $configData->setCheckUpdates($checkUpdatesEnabled);
        $configData->setCheckNotices($checkNoticesEnabled);
        $configData->setEncryptSession($encryptSessionEnabled);
    }

    /**
     * @throws ValidationException
     */
    private function handleEventsConfig(ConfigDataInterface $configData, EventMessage $eventMessage): void
    {
        $logEnabled = $this->request->analyzeBool('log_enabled', false);
        $syslogEnabled = $this->request->analyzeBool('syslog_enabled', false);
        $remoteSyslogEnabled = $this->request->analyzeBool('syslog_remote_enabled', false);
        $syslogServer = $this->request->analyzeString('syslog_remote_server');
        $syslogPort = $this->request->analyzeInt('syslog_remote_port', 0);

        $configData->setLogEnabled($logEnabled);
        $configData->setLogEvents(
            $this->request->analyzeArray(
                'log_events',
                fn($items) => ConfigInput::events($items),
                []
            )
        );

        $configData->setSyslogEnabled($syslogEnabled);

        if ($remoteSyslogEnabled) {
            if (!$syslogServer || !$syslogPort) {
                throw new ValidationException(SPException::ERROR, __u('Missing remote syslog parameters'));
            }

            $configData->setSyslogRemoteEnabled(true);
            $configData->setSyslogServer($syslogServer);
            $configData->setSyslogPort($syslogPort);

            if ($configData->isSyslogRemoteEnabled() === false) {
                $eventMessage->addDescription(__u('Remote syslog enabled'));
            }
        } elseif ($configData->isSyslogRemoteEnabled()) {
            $configData->setSyslogRemoteEnabled(false);

            $eventMessage->addDescription(__u('Remote syslog disabled'));
        }
    }

    /**
     * @throws ValidationException
     */
    private function handleProxyConfig(ConfigDataInterface $configData, EventMessage $eventMessage): void
    {
        $proxyEnabled = $this->request->analyzeBool('proxy_enabled', false);
        $proxyServer = $this->request->analyzeString('proxy_server');
        $proxyPort = $this->request->analyzeInt('proxy_port', 8080);
        $proxyUser = $this->request->analyzeString('proxy_user');
        $proxyPass = $this->request->analyzeEncrypted('proxy_pass');

        if ($proxyEnabled && (!$proxyServer || !$proxyPort)) {
            throw new ValidationException(SPException::ERROR, __u('Missing Proxy parameters '));
        }

        if ($proxyEnabled) {
            $configData->setProxyEnabled(true);
            $configData->setProxyServer($proxyServer);
            $configData->setProxyPort($proxyPort);
            $configData->setProxyUser($proxyUser);

            if ($proxyPass !== '***') {
                $configData->setProxyPass($proxyPass);
            }

            if ($configData->isProxyEnabled() === false) {
                $eventMessage->addDescription(__u('Proxy enabled'));
            }
        } elseif ($configData->isProxyEnabled()) {
            $configData->setProxyEnabled(false);

            $eventMessage->addDescription(__u('Proxy disabled'));
        }
    }

    /**
     * @throws UnauthorizedActionException
     * @throws ValidationException
     */
    private function handleAuthConfig(ConfigDataInterface $configData, EventMessage $eventMessage): void
    {
        $authBasicEnabled = $this->request->analyzeBool('authbasic_enabled', false);
        $authBasicAutologinEnabled = $this->request->analyzeBool('authbasic_autologin_enabled', false);
        $authBasicDomain = $this->request->analyzeString('authbasic_domain');
        $authSsoDefaultGroup = $this->request->analyzeInt('sso_default_group');
        $authSsoDefaultProfile = $this->request->analyzeInt('sso_default_profile');

        if ($authBasicEnabled) {
            $configData->setAuthBasicEnabled(true);
            $configData->setAuthBasicAutoLoginEnabled($authBasicAutologinEnabled);
            $configData->setAuthBasicDomain($authBasicDomain);
            $configData->setSsoDefaultGroup($authSsoDefaultGroup);
            $configData->setSsoDefaultProfile($authSsoDefaultProfile);

            if ($configData->isAuthBasicEnabled() === false) {
                $eventMessage->addDescription(__u('Auth Basic enabled'));
            }
        } elseif ($configData->isAuthBasicEnabled()) {
            $configData->setAuthBasicEnabled(false);
            $configData->setAuthBasicAutoLoginEnabled(false);

            $eventMessage->addDescription(__u('Auth Basic disabled'));
        }

        $rawDefaultDays = $this->request->analyzeString('auth_token_default_time');
        $rawMaxDays = $this->request->analyzeString('auth_token_max_time');

        if ($rawDefaultDays !== null || $rawMaxDays !== null) {
            $currentDefault = $configData->getAuthTokenDefaultTime();
            $currentMax = $configData->getAuthTokenMaxTime();
            $newMax = $currentMax;
            $newDefault = $currentDefault;

            if ($rawMaxDays !== null) {
                if (preg_match('/^\d+$/', $rawMaxDays) !== 1 || (int)$rawMaxDays <= 0) {
                    throw new ValidationException(__u('Invalid maximum token lifetime'));
                }

                $parsedMax = (int)$rawMaxDays * 86400;

                if (!$this->session->getUserData()->isAdminApp && $parsedMax !== $currentMax) {
                    throw new UnauthorizedActionException();
                }

                $newMax = $parsedMax;
            }

            if ($rawDefaultDays !== null) {
                if (preg_match('/^\d+$/', $rawDefaultDays) !== 1 || (int)$rawDefaultDays <= 0) {
                    throw new ValidationException(__u('Invalid default token lifetime'));
                }

                $newDefault = (int)$rawDefaultDays * 86400;
            }

            if ($newDefault > $newMax) {
                throw new ValidationException(__u('Default token lifetime cannot exceed the maximum lifetime'));
            }

            if ($rawMaxDays !== null && $this->session->getUserData()->isAdminApp) {
                $configData->setAuthTokenMaxTime($newMax);
            }

            if ($rawDefaultDays !== null) {
                $configData->setAuthTokenDefaultTime($newDefault);
            }
        }
    }

    /**
     * @throws SPException
     * @throws SessionTimeout
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_GENERAL);
    }
}
