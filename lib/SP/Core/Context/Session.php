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

namespace SP\Core\Context;

use Exception;
use SessionHandlerInterface;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Auth\Dtos\PendingLogin;
use SP\Domain\Core\Context\ContextException;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Totp\Dtos\TotpCandidate;
use SP\Domain\Totp\Dtos\TotpCandidateFlow;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;

use function SP\getLastCaller;
use function SP\logger;
use function SP\processException;

/**
 * Class Session
 */
class Session extends ContextBase implements SessionContext
{
    private bool $stagingVault = false;
    private ?VaultInterface $stagedVault = null;

    public function __construct(?SessionHandlerInterface $sessionHandler = null)
    {
        parent::__construct();

        if ($sessionHandler) {
            session_set_save_handler($sessionHandler);
        }
    }

    /**
     * Closes session
     */
    public static function close(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_commit();

            logger(sprintf('Session close: caller=%s', getLastCaller()));
        }
    }

    /**
     * Invalidates all session context entries and destroys any active PHP session.
     */
    public function invalidate(): void
    {
        $this->clearAuthentication();
        SessionLifecycleHandler::destroyIfActive();
    }

    public function clearAuthentication(): void
    {
        if ($this->isInitialized()) {
            $this->setContextKey('pendingLogin', null);
            $this->setPendingKeyHandle(null);
            $this->setPendingKeyEnvelope(null);
            $this->setPendingUnlockRequired(false);
            $this->setContextKey('totpRecoveryProof', null);
            $this->setContextKey('totpRecoveryNotice', null);
            $this->setTotpRecoveryCsrf(null);
            $this->setContextKey('totpDisableCsrf', null);
            $this->setContextKey('totpEnrollCsrf', null);
            $this->setContextKey('totpDisableConfirmation', null);
            $this->setContextKey('totpRegenerateConfirmation', null);
            $this->setContextKey('totpRegenerateCsrf', null);
            $this->setContextKey('totpSessionGeneration', null);
            $this->setContextKey('totpPolicySessionGeneration', null);
            $this->setContextKey('totpRecoveryEnabledAtLogin', null);
            $this->setContextKey('totpCandidate', null);
            $this->setContextKey('completionCookieDigest', null);
            $this->setContextKey('vault', null);
            $this->setContextKey('tempmasterpass', null);
            $this->setContextKey('user', null);
            $this->setContextKey('userProfile', null);
            $this->setContextKey('authCompleted', false);
            $this->setContextKey('status', null);
            $this->setContextKey('accountAcl', null);
            $this->setContextKey('lastActivity', 0);
            $this->setContextKey('sidStartTime', 0);
            $this->setContextKey('startActivity', 0);
            $this->setContextKey('sessionTimeout', null);
            $this->setContextKey('accountsCache', null);
            $this->setContextKey('pubkey', null);
            $this->setContextKey('csrf', null);
        }
    }

    public function getPendingLogin(): ?PendingLogin
    {
        return $this->getContextKey('pendingLogin');
    }

    public function getPendingKeyHandle(): ?string
    {
        return $this->getContextKey('pendingKeyHandle');
    }

    /** @return array{payload:string, key:string}|null */
    public function getPendingKeyEnvelope(): ?array
    {
        return $this->getContextKey('pendingKeyEnvelope');
    }

    /** @param array{payload:string, key:string}|null $envelope */
    public function setPendingKeyEnvelope(?array $envelope): void
    {
        $this->setContextKey('pendingKeyEnvelope', $envelope);
    }

    public function isPendingUnlockRequired(): bool
    {
        return (bool)$this->getContextKey('pendingUnlockRequired', false);
    }

    public function setPendingUnlockRequired(bool $required): void
    {
        $this->setContextKey('pendingUnlockRequired', $required);
    }

    public function setPendingKeyHandle(?string $handle): void
    {
        $this->setContextKey('pendingKeyHandle', $handle);
    }

    public function getTotpSessionGeneration(): ?string
    {
        return $this->getContextKey('totpSessionGeneration');
    }

    public function getTotpPolicySessionGeneration(): ?string
    {
        return $this->getContextKey('totpPolicySessionGeneration');
    }

    public function setTotpPolicySessionGeneration(?string $generation): void
    {
        $this->setContextKey('totpPolicySessionGeneration', $generation);
    }

    public function wasEstablishedWithTotpRecovery(): bool
    {
        return $this->getContextKey('totpRecoveryEnabledAtLogin') === true;
    }

    public function setTotpRecoveryEnabledAtLogin(bool $enabled): void
    {
        $this->setContextKey('totpRecoveryEnabledAtLogin', $enabled);
    }

    public function setTotpSessionGeneration(?string $generation): void
    {
        $this->setContextKey('totpSessionGeneration', $generation);
    }

    public function setPendingLogin(PendingLogin $pending): void
    {
        $this->setContextKey('pendingLogin', $pending);
    }

    public function getTotpRecoveryProof(): ?TotpMutationProof
    {
        return $this->getContextKey('totpRecoveryProof');
    }

    public function getTotpRecoveryCsrf(): ?string
    {
        return $this->getContextKey('totpRecoveryCsrf');
    }

    public function setTotpRecoveryCsrf(#[\SensitiveParameter] ?string $token): void
    {
        $this->setContextKey('totpRecoveryCsrf', $token);
    }

    public function setTotpRecoveryProof(?TotpMutationProof $proof): void
    {
        // A new sign-in sets the notice. Discarding proof never resolves recovery.
        $this->setContextKey('totpRecoveryNotice', $proof?->usedRecoveryCode() ?? $this->hasTotpRecoveryNotice());
        $this->setContextKey('totpRecoveryProof', $proof);
    }

    public function hasTotpRecoveryNotice(): bool
    {
        // Sessions opened before the notice had its own flag may still carry proof.
        return $this->getContextKey('totpRecoveryNotice') ?? $this->getTotpRecoveryProof()?->usedRecoveryCode() ?? false;
    }

    public function clearTotpRecoveryNotice(): void
    {
        $this->setContextKey('totpRecoveryNotice', false);
    }

    public function getTotpDisableConfirmation(): ?TotpDisableConfirmation
    {
        return $this->readTotpConfirmation('totpDisableConfirmation');
    }

    public function getTotpRegenerateConfirmation(): ?TotpDisableConfirmation
    {
        return $this->readTotpConfirmation('totpRegenerateConfirmation');
    }

    private function readTotpConfirmation(string $key): ?TotpDisableConfirmation
    {
        $confirmation = $this->getContextKey($key);

        return $confirmation === null ? null : new TotpDisableConfirmation(
            $confirmation['ticket'],
            $confirmation['scope'],
            $confirmation['expires'],
        );
    }

    public function setTotpDisableConfirmation(#[\SensitiveParameter] ?TotpDisableConfirmation $confirmation): void
    {
        $this->writeTotpConfirmation('totpDisableConfirmation', $confirmation);
    }

    public function setTotpRegenerateConfirmation(#[\SensitiveParameter] ?TotpDisableConfirmation $confirmation): void
    {
        $this->writeTotpConfirmation('totpRegenerateConfirmation', $confirmation);
    }

    private function writeTotpConfirmation(string $key, #[\SensitiveParameter] ?TotpDisableConfirmation $confirmation): void
    {
        $this->setContextKey($key, $confirmation === null ? null : [
            'ticket' => $confirmation->ticket,
            'scope' => $confirmation->scope,
            'expires' => $confirmation->expires,
        ]);
    }

    public function getTotpRegenerateCsrf(): ?string
    {
        return $this->getContextKey('totpRegenerateCsrf');
    }

    public function initializeTotpRegenerateCsrf(): string
    {
        $token = $this->getTotpRegenerateCsrf();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $this->setContextKey('totpRegenerateCsrf', $token);
        }

        return $token;
    }

    public function getTotpDisableCsrf(): ?string
    {
        return $this->getContextKey('totpDisableCsrf');
    }

    // Disable forms can open before any recent proof exists and stay open across session ID rotation.
    public function initializeTotpDisableCsrf(): string
    {
        $token = $this->getTotpDisableCsrf();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $this->setContextKey('totpDisableCsrf', $token);
        }

        return $token;
    }

    public function getTotpEnrollCsrf(): ?string
    {
        return $this->getContextKey('totpEnrollCsrf');
    }

    // Self-service enrollment opens before any TOTP proof exists and stays open across session ID rotation.
    public function initializeTotpEnrollCsrf(): string
    {
        $token = $this->getTotpEnrollCsrf();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $this->setContextKey('totpEnrollCsrf', $token);
        }

        return $token;
    }

    public function rotateTotpRecovery(string $oldBinding, string $newBinding, int $now): void
    {
        $proof = $this->getTotpRecoveryProof()?->afterSessionRotation($oldBinding, $newBinding, $now);
        $this->setContextKey('totpRecoveryNotice', $this->hasTotpRecoveryNotice());
        $this->setContextKey('totpRecoveryProof', $proof);
        if ($proof === null) {
            $this->setTotpRecoveryCsrf(null);
        }

        $candidate = $this->getTotpCandidate();
        $allowedFlow = $candidate !== null && (
            $candidate->flow === TotpCandidateFlow::SelfEnroll
            || ($candidate->flow === TotpCandidateFlow::Replace && $proof !== null)
        );
        if (!$allowedFlow || !$candidate->isCurrent($oldBinding, $now)) {
            $this->setTotpCandidate(null);
        } else {
            $this->setTotpCandidate($candidate->withBinding($newBinding));
        }
    }

    public function getTotpCandidate(): ?TotpCandidate
    {
        $candidate = $this->getContextKey('totpCandidate');

        return $candidate instanceof TotpCandidate ? $candidate : null;
    }

    public function setTotpCandidate(#[\SensitiveParameter] ?TotpCandidate $candidate): void
    {
        $this->setContextKey('totpCandidate', $candidate);
    }

    /**
     * Invalidates the active session and reinitializes a clean in-memory context.
     *
     * @throws ContextException
     * @throws SPException
     */
    public function restart(): void
    {
        $this->invalidate();
        $this->resetContext();
        SessionLifecycleHandler::startFresh();
        $this->initialize();
    }

    /**
     * Devuelve el tema visual utilizado en sysPass
     */
    public function getTheme(): string
    {
        return $this->getContextKey('theme');
    }

    /**
     * Return a context variable's value
     */
    protected function getContextKey(string $key, mixed $default = null): mixed
    {
        try {
            return parent::getContextKey($key, $default);
        } catch (ContextException $e) {
            processException($e);
        }

        return $default;
    }

    /**
     * Establece el tema visual utilizado en sysPass
     */
    public function setTheme(string $theme): void
    {
        $this->setContextKey('theme', $theme);
    }


    /**
     * Set a context variable and its value
     *
     * @template T
     * @param T $value
     * @return T
     */
    protected function setContextKey(string $key, mixed $value): mixed
    {
        try {
            if (PHP_SESSION_ACTIVE !== session_status()) {
                logger('Session locked; key=' . $key);
            }

            return parent::setContextKey($key, $value);
        } catch (ContextException $e) {
            processException($e);
        }

        return null;
    }

    /**
     * Establecer la hora de carga de la configuración
     */
    public function setConfigTime(int $time): void
    {
        $this->setContextKey('configTime', $time);
    }

    /**
     * Devolver la hora de carga de la configuración
     */
    public function getConfigTime(): int
    {
        return (int)$this->getContextKey('configTime');
    }

    /**
     * Establece los datos del usuario en la sesión.
     */
    public function setUserData(?UserDto $userDto = null): void
    {
        $this->setContextKey('user', $userDto);
    }

    /**
     * Obtiene el objeto de perfil de usuario de la sesión.
     */
    public function getUserProfile(): ?ProfileData
    {
        return $this->getContextKey('userProfile');
    }

    /**
     * Establece el objeto de perfil de usuario en la sesión.
     */
    public function setUserProfile(ProfileData $profileData): void
    {
        $this->setContextKey('userProfile', $profileData);
    }

    public function getSearchFilters(): ?AccountSearchFilterDto
    {
        return $this->getContextKey('searchFilters');
    }

    public function setSearchFilters(AccountSearchFilterDto $searchFilters): void
    {
        $this->setContextKey('searchFilters', $searchFilters);
    }

    public function resetAccountAcl(): void
    {
        $this->setContextKey('accountAcl', null);
    }

    /**
     * Returns whether the user is logged in
     */
    public function isLoggedIn(): bool
    {
        return $this->getPendingLogin() === null
            && $this->getUserData()->login
            && $this->getUserData()->preferences !== null;
    }

    /**
     * Devuelve los datos del usuario en la sesión.
     */
    public function getUserData(): UserDto
    {
        return $this->getContextKey('user') ?? new UserDto();
    }

    /**
     * Establecer si el usuario está completamente autorizado
     */
    public function setAuthCompleted(bool $bool): void
    {
        $this->setContextKey('authCompleted', $bool);
    }

    /**
     * Devolver si el usuario está completamente logeado
     */
    public function getAuthCompleted(): bool
    {
        return $this->getPendingLogin() === null && (bool)$this->getContextKey('authCompleted', false);
    }

    /**
     * Devolver la clave maestra temporal
     */
    public function getTemporaryMasterPass(): ?string
    {
        return $this->getContextKey('tempmasterpass');
    }

    /**
     * Sets a temporary master password
     */
    public function setTemporaryMasterPass(string $password): void
    {
        $this->setContextKey('tempmasterpass', $password);
    }

    /**
     * Devolver la clave pública
     */
    public function getPublicKey(): ?string
    {
        return $this->getContextKey('pubkey');
    }

    /**
     * Establecer la clave pública
     */
    public function setPublicKey(string $key): void
    {
        $this->setContextKey('pubkey', $key);
    }

    /**
     * Devuelve el timeout de la sesión
     */
    public function getSessionTimeout(): ?int
    {
        return $this->getContextKey('sessionTimeout');
    }

    /**
     * Establecer el timeout de la sesión
     */
    public function setSessionTimeout(int $timeout): int
    {
        $this->setContextKey('sessionTimeout', $timeout);

        return $timeout;
    }

    /**
     * Devuelve la hora de la última actividad
     */
    public function getLastActivity(): int
    {
        return $this->getContextKey('lastActivity', 0);
    }

    /**
     * Establece la hora de la última actividad
     */
    public function setLastActivity(int $time): void
    {
        $this->setContextKey('lastActivity', $time);
    }

    /**
     * Devuelve la hora de inicio de actividad.
     */
    public function getStartActivity(): int
    {
        return $this->getContextKey('startActivity', 0);
    }

    /**
     * Establecer el lenguaje de la sesión
     */
    public function setLocale(string $locale): void
    {
        $this->setContextKey('locale', $locale);
    }

    /**
     * Devuelve el lenguaje de la sesión
     */
    public function getLocale(): ?string
    {
        return $this->getContextKey('locale');
    }

    /**
     * Devolver el color asociado a una cuenta
     */
    public function getAccountColor(): string
    {
        return $this->getContextKey('accountcolor');
    }

    /**
     * Establece el color asociado a una cuenta
     */
    public function setAccountColor(array $color): void
    {
        $this->setContextKey('accountcolor', $color);
    }

    /**
     * Devuelve el estado de la aplicación
     */
    public function getAppStatus(): ?string
    {
        return $this->getContextKey('status');
    }

    /**
     * Establecer el estado de la aplicación
     */
    public function setAppStatus(string $status): void
    {
        $this->setContextKey('status', $status);
    }

    /**
     * Return the CSRF key
     */
    public function getCSRF(): ?string
    {
        return $this->getContextKey('csrf');
    }

    /**
     * Set the CSRF key
     */
    public function setCSRF(string $csrf): void
    {
        $this->setContextKey('csrf', $csrf);
    }

    /**
     * Reset del estado de la aplicación
     */
    public function resetAppStatus(): ?bool
    {
        return $this->setContextKey('status', null);
    }

    /**
     * Devuelve la clave maestra encriptada
     */
    public function getVault(): ?VaultInterface
    {
        return $this->stagingVault ? $this->stagedVault : $this->getContextKey('vault');
    }

    /**
     * Establecer la clave maestra encriptada
     */
    public function setVault(VaultInterface $vault): void
    {
        if ($this->stagingVault) {
            $this->stagedVault = $vault;
            return;
        }

        $this->setContextKey('vault', $vault);
    }

    /**
     * Keep the recovered key outside persisted session state during login preparation.
     * @param callable(): void $loadKey
     */
    public function stageVault(callable $loadKey): ?VaultInterface
    {
        $this->stagingVault = true;
        try {
            $loadKey();

            return $this->stagedVault;
        } finally {
            $this->stagingVault = false;
            $this->stagedVault = null;
        }
    }

    /**
     * Establece la cache de cuentas
     */
    public function setAccountsCache(array $accountsCache): void
    {
        $this->setContextKey('accountsCache', $accountsCache);
    }

    /**
     * Devuelve la cache de cuentas
     *
     * @return AccountCacheDto[]|null
     */
    public function getAccountsCache(): ?array
    {
        return $this->getContextKey('accountsCache');
    }

    /**
     * @throws ContextException
     * @throws SPException
     */
    public function initialize(): void
    {
        try {
            SessionLifecycleHandler::start();
        } catch (Exception $e) {
            throw ContextException::from($e);
        }

        $this->setContextReference($_SESSION);

        $digest = $this->getContextKey('completionCookieDigest');
        $cookie = $_COOKIE[SessionLifecycleHandler::completionCookieName()] ?? null;
        if ($digest !== null && (!is_string($digest) || !is_string($cookie)
                || !hash_equals($digest, hash('sha256', $cookie)))) {
            $this->clearAuthentication();
        }

        if ($this->getSidStartTime() === 0) {
            $this->setSidStartTime(time());
            $this->setStartActivity(time());
        }
    }

    public function requireCompletionCookie(#[\SensitiveParameter] string $cookie): void
    {
        $this->setContextKey('completionCookieDigest', hash('sha256', $cookie));
    }

    /**
     * Devuelve la hora en la que el SID de sesión fue creado
     */
    public function getSidStartTime(): int
    {
        return $this->getContextKey('sidStartTime', 0);
    }

    /**
     * Establece la hora de creación del SID
     */
    public function setSidStartTime(int $time): int
    {
        $this->setContextKey('sidStartTime', $time);

        return $time;
    }

    /**
     * Establece la hora de inicio de actividad
     */
    public function setStartActivity(int $time): int
    {
        $this->setContextKey('startActivity', $time);

        return $time;
    }

    public function setPluginKey(string $pluginName, string $key, mixed $value): mixed
    {
        /** @var ContextCollection $ctxKey */
        $ctxKey = $this->getContextKey($pluginName, new ContextCollection());
        $ctxKey->set($key, $value);

        $this->setContextKey($pluginName, $value);

        return $value;
    }

    public function getPluginKey(string $pluginName, string $key): mixed
    {
        /** @var ContextCollection $ctxKey */
        $ctxKey = $this->getContextKey($pluginName);

        return $ctxKey?->get($key);
    }
}
