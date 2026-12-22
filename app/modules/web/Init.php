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

declare(strict_types=1);

namespace SP\Modules\Web;

use Exception;
use Klein\Klein;
use SessionHandlerInterface;
use SP\Core\Context\ContextBase;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Crypt\Session as CryptSession;
use SP\Core\HttpModuleBase;
use SP\Core\ModuleDependencies;
use SP\Core\ProvidersHelper;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Common\Providers\Address;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\ContextException;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Exceptions\ConfigException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\InitializationException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Database\Ports\DatabaseUtilInterface;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\ItemPreset\Models\SessionTimeout;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Domain\ItemPreset\Ports\ItemPresetService;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\User\Ports\UserProfileService;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Controllers\ConfigEncryption\SaveTempController;
use SP\Modules\Web\Controllers\ConfigGeneral\SaveController as ConfigGeneralSaveController;
use SP\Modules\Web\Controllers\ConfigManager\IndexController as ConfigManagerIndexController;
use SP\Modules\Web\Controllers\Error\DatabaseConnectionController;
use SP\Modules\Web\Controllers\Error\DatabaseErrorController;
use SP\Modules\Web\Controllers\Error\IndexController as ErrorIndexController;
use SP\Modules\Web\Controllers\Error\MaintenanceErrorController;
use SP\Modules\Web\Controllers\Install\IndexController as InstallIndexController;
use SP\Modules\Web\Controllers\Install\InstallController;
use SP\Modules\Web\Controllers\Items\AccountsUserController;
use SP\Modules\Web\Controllers\Items\CategoriesController;
use SP\Modules\Web\Controllers\Items\ClientsController;
use SP\Modules\Web\Controllers\Items\NotificationsController;
use SP\Modules\Web\Controllers\Items\TagsController;
use SP\Modules\Web\Controllers\Login\ChallengeController;
use SP\Modules\Web\Controllers\Login\EnrollmentController;
use SP\Modules\Web\Controllers\Login\IndexController as LoginIndexController;
use SP\Modules\Web\Controllers\Login\LoginController;
use SP\Modules\Web\Controllers\Login\LogoutController;
use SP\Modules\Web\Controllers\Login\RecoveryController;
use SP\Modules\Web\Controllers\Login\SessionEndNotice;
use SP\Modules\Web\Controllers\AccessManager\IndexController as AccessManagerIndexController;
use SP\Modules\Web\Controllers\Resource\CssController;
use SP\Modules\Web\Controllers\Resource\JsController;
use SP\Modules\Web\Controllers\Status\CheckNoticesController;
use SP\Modules\Web\Controllers\Status\CheckReleaseController;
use SP\Modules\Web\Controllers\Upgrade\IndexController as UpgradeIndexController;
use SP\Modules\Web\Controllers\Upgrade\UpgradeController;
use SP\Modules\Web\Controllers\User\SearchController as UserSearchController;
use SP\Modules\Web\Controllers\UserSettingsGeneral\SaveController;
use SP\Modules\Web\Controllers\UserSettingsManager\IndexController as UserSettingsIndexController;
use SP\Modules\Web\Controllers\UserSettingsManager\IndexFragmentController as UserSettingsIndexFragmentController;
use function SP\logger;
use function SP\processException;

/**
 * Class Init
 */
final class Init extends HttpModuleBase
{
    /**
     * List of controllers that don't need to perform fully initialization
     * like: install/database checks, session/event handlers initialization
     */
    private const PARTIAL_INIT = [
        CssController::class,
        JsController::class,
        InstallIndexController::class,
        InstallController::class,
        CheckNoticesController::class,
        CheckReleaseController::class,
        UpgradeIndexController::class,
        UpgradeController::class,
        DatabaseConnectionController::class,
        DatabaseErrorController::class,
        MaintenanceErrorController::class,
        ErrorIndexController::class,
    ];
    /**
     * List of controllers that don't need to update the user's session activity
     */
    private const NO_SESSION_ACTIVITY = [
        ChallengeController::class,
        EnrollmentController::class,
        AccountsUserController::class,
        CategoriesController::class,
        ClientsController::class,
        NotificationsController::class,
        TagsController::class,
        LoginController::class,
    ];
    /**
     * List of controllers that needs to keep the session opened
     */
    private const NO_SESSION_CLOSE = [
        ConfigGeneralSaveController::class,
        LoginController::class,
        LogoutController::class,
        ChallengeController::class,
        EnrollmentController::class,
        RecoveryController::class,
        SaveController::class,
        SaveTempController::class,
        ConfigManagerIndexController::class,
        UserSettingsIndexController::class,
        UserSettingsIndexFragmentController::class,
        AccessManagerIndexController::class,
        UserSearchController::class,
    ];
    /**
     * Routes
     */
    public const  ROUTE_INSTALL                   = 'install';
    public const  ROUTE_ERROR_DATABASE_CONNECTION = 'error/databaseConnection';
    public const  ROUTE_ERROR_MAINTENANCE         = 'error/maintenanceError';
    public const  ROUTE_ERROR_DATABASE            = 'error/databaseError';
    public const  ROUTE_UPGRADE                   = 'upgrade';


    private bool $isIndex = false;

    public function __construct(
        ModuleDependencies                   $dependencies,
        ProvidersHelper                      $providersHelper,
        RequestService                       $request,
        Klein                                $router,
        AppLockHandler                       $appLock,
        private readonly CsrfHandler         $csrf,
        private readonly LanguageInterface   $language,
        private readonly ItemPresetService   $itemPresetService,
        private readonly DatabaseUtilInterface $databaseUtil,
        private readonly UserProfileService  $userProfileService,
        private readonly UriContextInterface $uriContext,
        private readonly MasterPasswordRequestLock $masterPasswordRequestLock,
        private readonly WebTotpRecoveryRepository $totpState,
        private readonly TotpPolicyRepository $totpPolicy,
        private readonly ShellSession $shellSession,
        private readonly ?SessionHandlerInterface $sessionHandler = null,
        private readonly bool $totpRecoveryEnabled = false,
    ) {
        parent::__construct(
            $dependencies,
            $providersHelper,
            $request,
            $router,
            $appLock
        );
    }

    /**
     * Initialize Web App
     *
     * @param string $controller
     *
     * @throws ConstraintException
     * @throws InitializationException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws SPException
     * @throws ContextException
     * @throws ConfigException
     */
    public function initialize(string $controller): void
    {
        logger(__METHOD__);

        if ($this->sessionHandler !== null) {
            session_set_save_handler($this->sessionHandler);
        }

        $this->isIndex = $controller === 'index';

        $this->context->initialize();
        $this->invalidatePreRecoverySession();
        $this->checkPendingLoginRoute($controller);

        $isReload = $this->request->checkReload();

        // Volver a cargar la configuración si se recarga la página
        if ($isReload) {
            logger('Browser reload');

            $this->context->setAppStatus(ContextBase::APP_STATUS_RELOADED);
            $this->config->reload();
        }

        // Setup language
        $this->language->setLanguage($isReload);

        $partialInit = in_array($controller, self::PARTIAL_INIT, true)
            || ($controller === LogoutController::class && $this->context instanceof Session
                && $this->context->getPendingLogin() !== null);

        if (!$partialInit) {
            if (!$this->checkInstalled()) {
                logger('Not installed', 'ERROR');
                $this->router->response()->redirect($this->getUriFor(self::ROUTE_INSTALL))->send();
                throw new InitializationException('Not installed');
            }
            if (!$this->databaseUtil->checkDatabaseConnection()) {
                logger('Database connection error', 'ERROR');
                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_DATABASE_CONNECTION))->send();
                throw new InitializationException('Database connection error');
            }
            if ($this->checkMaintenanceMode()) {
                logger('Maintenance mode', 'INFO');
                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_MAINTENANCE))->send();
                throw new InitializationException('Maintenance mode');
            }
            if ($this->checkUpgradeNeeded()) {
                logger('Upgrade needed', 'INFO');
                $this->config->generateUpgradeKey();
                $this->router->response()->redirect($this->getUriFor(self::ROUTE_UPGRADE))->send();
                throw new InitializationException('Upgrade needed');
            }
            if (!$this->databaseUtil->checkDatabaseTables($this->configData->getDbName())) {
                logger('Database checking error', 'ERROR');
                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_DATABASE))->send();
                throw new InitializationException('Database checking error');
            }
        }

        if (!$partialInit) {
            $this->masterPasswordRequestLock->acquire();
        }
        if (!$partialInit
            || $controller === CheckReleaseController::class || $controller === CheckNoticesController::class
        ) {
            $this->refreshSessionAccess();
        }

        // Initialize event handlers
        $this->initEventHandlers($partialInit);

        if ($partialInit === false) {
            $updateActivity = !in_array($controller, self::NO_SESSION_ACTIVITY, true);

            // Initialize user session context (always check expiration, only bump activity when allowed)
            $this->initUserSession($updateActivity);

            if ($this->context instanceof SessionContext && $this->context->isLoggedIn()) {
                $temporaryKey = $this->context->getTemporaryMasterPass();
                if ($temporaryKey !== null && $temporaryKey !== '') {
                    $this->context->setTemporaryMasterPass('');
                }
            }

            // Runtime plugin loading is intentionally disabled and deferred to a follow-up task

            if ($this->context->isLoggedIn()
                && $this->context->getAppStatus() === ContextBase::APP_STATUS_RELOADED
            ) {
                logger('Reload user profile');

                // Recargar los permisos del perfil de usuario
                $this->context->setUserProfile(
                    $this->userProfileService
                        ->getById($this->context->getUserData()->userProfileId)
                        ->hydrate(ProfileData::class)
                );
            }

            // Recovery validates the locked session token for both native forms and JSON clients.
            if ($controller !== RecoveryController::class && !$this->csrf->check()) {
                throw new InitializationException('Invalid request token');
            }

            // Initialize CSRF
            $this->csrf->initialize();

            // Validate page identity while invalidation can still destroy the stored session.
            if (!in_array($controller, [LoginIndexController::class, LoginController::class, LogoutController::class], true)
                && is_subclass_of($controller, ControllerBase::class)
                && $this->context instanceof SessionContext
            ) {
                $this->shellSession->authorize($this->context, $this->configData);
            }
        }

        // Do not keep the PHP's session opened
        if (!in_array($controller, self::NO_SESSION_CLOSE, true)) {
            Session::close();
        }
    }

    private function invalidatePreRecoverySession(): void
    {
        if ($this->totpRecoveryEnabled && $this->context instanceof Session
            && !$this->context->wasEstablishedWithTotpRecovery()
            && ($this->context->getPendingLogin() !== null || $this->context->getAuthCompleted() || $this->context->isLoggedIn())
        ) {
            $this->invalidateOutdatedSession($this->context);
        }
    }

    private function checkPendingLoginRoute(string $controller): void
    {
        if (!$this->context instanceof Session || ($pending = $this->context->getPendingLogin()) === null) {
            return;
        }

        $allowed = match ($pending->step) {
            PendingLoginStep::Challenge => ChallengeController::class,
            PendingLoginStep::Enrollment => EnrollmentController::class,
        };

        $resume = $controller === LoginIndexController::class && $this->request->getMethod() === Method::GET;
        $stylesheet = $controller === CssController::class && $this->request->getMethod() === Method::GET;

        if ($controller !== $allowed && $controller !== LogoutController::class && !$resume && !$stylesheet) {
            Session::close();
            throw new UnauthorizedPageException(SPException::INFO);
        }
    }

    private function refreshSessionAccess(): void
    {
        if (!$this->context instanceof Session) {
            return;
        }
        $userId = $this->context->getPendingLogin()?->userId
            ?? ($this->context->getAuthCompleted() ? $this->context->getUserData()->id : null);
        if ($userId === null) {
            return;
        }

        try {
            $state = $this->totpState->enabledSessionState($userId);
        } catch (NoSuchItemException) {
            $this->invalidateOutdatedSession($this->context);
        }

        if ($this->context->getTotpSessionGeneration() !== $state->generation
            || $this->context->getTotpPolicySessionGeneration() !== $this->totpPolicy->policySessionGeneration()) {
            $this->invalidateOutdatedSession($this->context);
        }

        if ($this->context->getAuthCompleted()) {
            $user = $this->context->getUserData();
            if ($user->isAdminApp !== $state->isAdminApp || $user->isAdminAcc !== $state->isAdminAcc) {
                $this->context->setUserData($user->mutate([
                    'isAdminApp' => $state->isAdminApp,
                    'isAdminAcc' => $state->isAdminAcc,
                ]));
            }
        }
    }

    private function invalidateOutdatedSession(Session $session): never
    {
        $wasLoggedIn = $session->isLoggedIn();
        $session->invalidate();
        if ($wasLoggedIn) {
            $this->router->response()->header('X-SysPass-Session-Ended', '1');
            SessionEndNotice::Ended->storeAfterInvalidation();
        }

        throw new UnauthorizedPageException(SPException::INFO);
    }

    /**
     * Comprueba que la aplicación esté instalada
     * Esta función comprueba si la aplicación está instalada. Si no lo está, redirige al instalador.
     */
    private function checkInstalled(): bool
    {
        return $this->configData->isInstalled()
               && $this->router->request()->param('r') !== 'install/index';
    }

    private function getUriFor(string $route): string
    {
        return (new Uri($this->uriContext->getWebRoot()))->addParam('r', $route)->getUri();
    }

    /**
     * Inicializar la sesión de usuario
     *
     * @throws SPException
     */
    private function initUserSession(bool $updateActivity = true): void
    {
        $lastActivity = $this->context->getLastActivity();
        $inMaintenance = $this->configData->isMaintenance();

        // Session timeout
        if ($lastActivity > 0
            && !$inMaintenance
            && time() > $lastActivity + $this->getSessionLifeTime()
        ) {
            $wasLoggedIn = $this->context->isLoggedIn();
            $this->restartSessionContext();
            if ($wasLoggedIn) {
                SessionEndNotice::Inactive->store();
            }

            return;
        }

        $sidStartTime = $this->context->getSidStartTime();

        // Regenerate session's ID frequently to avoid fixation
        if ($sidStartTime === 0) {
            // Try to set PHP's session lifetime
            @ini_set('session.gc_maxlifetime', (string)$this->getSessionLifeTime());
        } elseif ($updateActivity
                  && !$inMaintenance
                  && SessionLifecycleHandler::needsRegenerate($sidStartTime)
                  && $this->context->isLoggedIn()
        ) {
            try {
                $oldBinding = hash('sha256', session_id());
                CryptSession::reKey($this->context);
                if ($this->context instanceof Session) {
                    $this->context->rotateTotpRecovery($oldBinding, hash('sha256', session_id()), time());
                }
            } catch (CryptException $e) {
                logger($e->getMessage());

                $this->restartSessionContext();
                SessionEndNotice::Ended->store();

                return;
            } catch (SPException $e) {
                logger($e->getMessage());

                $this->context->invalidate();
                throw $e;
            }
        }

        if ($updateActivity) {
            $this->context->setLastActivity(time());
        }
    }

    /**
     * @throws SPException
     */
    private function restartSessionContext(): void
    {
        if ($this->context instanceof \SP\Domain\Core\Context\SessionContext) {
            $this->context->restart();

            return;
        }

        SessionLifecycleHandler::restart();
    }

    /**
     * Obtener el timeout de sesión desde la configuración.
     *
     * @return int con el tiempo en segundos
     */
    private function getSessionLifeTime(): int
    {
        $timeout = $this->context->getSessionTimeout();

        try {
            if ($this->isIndex || $timeout === null) {
                $userTimeout = $this->getSessionTimeoutForUser($timeout) ?: $this->configData->getSessionTimeout();

                logger('Session timeout: ' . $userTimeout);

                return $this->context->setSessionTimeout($userTimeout);
            }
        } catch (Exception $e) {
            processException($e);
        }

        return $timeout ?? $this->configData->getSessionTimeout();
    }

    /**
     * @throws ConstraintException
     * @throws InvalidArgumentException
     * @throws NoSuchPropertyException
     * @throws QueryException
     * @throws SPException
     */
    private function getSessionTimeoutForUser(?int $default = null): ?int
    {
        if ($this->context->isLoggedIn()) {
            $itemPreset = $this->itemPresetService->getForCurrentUser(ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT);

            if ($itemPreset !== null && ($sessionTimeout = $itemPreset->hydrate(SessionTimeout::class)) !== null) {
                if (Address::check(
                    $this->request->getClientAddress(),
                    $sessionTimeout->getAddress(),
                    $sessionTimeout->getMask()
                )
                ) {
                    return $sessionTimeout->getTimeout();
                }
            }
        }

        return $default;
    }

    public function getName(): string
    {
        return 'web';
    }
}
