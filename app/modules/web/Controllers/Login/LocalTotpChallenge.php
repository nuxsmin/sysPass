<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Domain\Auth\Dtos\PendingLogin;
use SP\Domain\Auth\Dtos\PendingLoginStep;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Ports\LoginService;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpSignInState;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Ports\UserService;
use SP\Domain\User\Ports\UserMasterPassService;

use function SP\__u;

final readonly class LocalTotpChallenge
{
    public function __construct(
        private ?UatPendingKeyStore $store,
        private MasterKeyStore $keys,
        private TotpRecoveryRepository $factors,
        private ConfigFileService $config,
        private RequestService $request,
        private UserService $users,
        private TotpSignInState $state,
        private LoginService $login,
        private EventDispatcherInterface $events,
        private CryptInterface $crypt,
        private UserMasterPassService $userMasterPass,
        private TemporaryMasterPassService $temporaryMasterPass,
        private ?LdapAuthService $ldap,
        private ?\Closure $cookieWriter = null,
    ) {
    }

    /** @param array{login:string,dn:string,directoryId:string}|null $ldapIdentity */
    public function issue(
        Session $session,
        PendingLogin $pending,
        UserDto $user,
        callable $loadKey,
        int $primaryAt,
        ?array $ldapIdentity = null,
    ): void {
        $config = $this->config->getConfigData();
        $rewrap = (bool)($this->request->analyzeString('oldpass') || $this->request->analyzeString('mpass'));
        $eligible = match ($pending->step) {
            PendingLoginStep::Challenge => $this->store !== null && !$rewrap && !$user->isChangedPass
                && $pending->provider === AuthType::Database
                && !$config->isAuthBasicEnabled() && !$config->isLdapEnabled() && !$user->isLdap,
            PendingLoginStep::Enrollment => $pending->provider === AuthType::Database
                || ($pending->provider === AuthType::Ldap && $config->isLdapEnabled())
                || ($pending->provider === AuthType::Browser && $config->isAuthBasicEnabled()),
        };
        if (!$eligible) {
            return;
        }
        $revision = $this->revision($user, $pending->provider);
        $version = $pending->step === PendingLoginStep::Challenge
            ? $this->factors->currentVersion($pending->userId)
            : null;
        if ($this->revision($this->currentUser($pending->userId), $pending->provider) !== $revision
            || ($pending->step === PendingLoginStep::Challenge && $version === null)
        ) {
            throw self::denied();
        }

        $credential = bin2hex(random_bytes(32));
        $binding = $this->binding($session, $pending, $credential);
        $handle = null;
        try {
            $session->stageVault(function () use (
                $session, $pending, $loadKey, $credential, $binding, $revision, $version, $primaryAt, $ldapIdentity, &$handle
            ): void {
                $wrapper = null;
                $temporaryGrant = null;
                $loadKey(static function (callable $persist, ?array $prepared = null, ?string $grant = null) use (
                    $pending, &$wrapper, &$temporaryGrant
                ): void {
                    if ($pending->step !== PendingLoginStep::Enrollment || $prepared === null || $grant === '') {
                        throw self::denied();
                    }
                    $wrapper = $prepared;
                    $temporaryGrant = $grant;
                });
                if (!$this->request->isHttps()) {
                    throw self::denied();
                }

                $payload = json_encode([
                    'binding' => $binding,
                    'masterKey' => base64_encode($this->keys->get()),
                    'revision' => $revision,
                    'enrollment' => $version?->enrollmentGeneration,
                    'set' => $version?->setGeneration,
                    'issued' => $primaryAt,
                    'wrapper' => $wrapper,
                    'temporaryGrant' => $temporaryGrant,
                    'ldapIdentity' => $ldapIdentity,
                ], JSON_THROW_ON_ERROR);
                if ($this->store !== null) {
                    $handle = $this->store->issue($binding, $payload);
                } else {
                    $key = $this->crypt->makeSecuredKey($credential);
                    if (!is_string($key)) {
                        throw self::denied();
                    }
                    $session->setPendingKeyEnvelope([
                        'payload' => $this->crypt->encrypt($payload, $key, $credential),
                        'key' => $key,
                    ]);
                    $handle = 'session';
                }
            });
            $session->setPendingKeyHandle($handle);
            if (!SessionLifecycleHandler::commitChecked() || !$this->cookie($credential, time() + UatPendingKeyStore::LIFETIME)) {
                throw self::denied();
            }
        } catch (\Throwable $failure) {
            if ($handle !== null && $handle !== 'session') {
                $this->store?->cancel($handle);
            }
            throw $failure;
        }
    }

    /** @return array{key: string, revision: string, version: TotpRecoveryVersion, issued: int} */
    public function claim(Session $session, PendingLogin $pending): array
    {
        $payload = $this->read($session, $pending, consume: true);
        return [
            'key' => $payload['key'],
            'revision' => $payload['revision'],
            'version' => new TotpRecoveryVersion($pending->userId, $payload['enrollment'], $payload['set']),
            'issued' => $payload['issued'],
        ];
    }

    /** @return array{key:string, revision:string, issued:int, enrollment:?string, set:?string, wrapper:?array{pass:string,key:string}, temporaryGrant:?string, ldapIdentity:?array{login:string,dn:string,directoryId?:string}} */
    public function enrollment(Session $session, PendingLogin $pending, bool $consume): array
    {
        if ($pending->step !== PendingLoginStep::Enrollment) {
            throw self::denied();
        }

        return $this->read($session, $pending, $consume);
    }

    /** @return array{key:string, revision:string, issued:int, enrollment:?string, set:?string, wrapper:?array{pass:string,key:string}, temporaryGrant:?string, ldapIdentity:?array{login:string,dn:string,directoryId?:string}} */
    private function read(Session $session, PendingLogin $pending, bool $consume): array
    {
        $credential = $_COOKIE[self::cookieName()] ?? null;
        if (!is_string($credential) || preg_match('/\A[a-f0-9]{64}\z/', $credential) !== 1
            || ($handle = $session->getPendingKeyHandle()) === null
        ) {
            throw self::denied();
        }
        $binding = $this->binding($session, $pending, $credential);
        if ($handle === 'session') {
            $envelope = $session->getPendingKeyEnvelope() ?? throw self::denied();
            $plain = $this->crypt->decrypt($envelope['payload'], $envelope['key'], $credential);
        } else {
            $store = $this->store ?? throw self::denied();
            $plain = $consume ? $store->claim($handle, $binding) : $store->readForEnrollment($handle, $binding);
        }
        $payload = json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
        $key = base64_decode($payload['masterKey'], true);
        if ($key === false || $key === '' || !hash_equals($binding, $payload['binding'])
            || $payload['issued'] > time() || $payload['issued'] <= time() - UatPendingKeyStore::LIFETIME
        ) {
            throw self::denied();
        }
        if ($consume) {
            // Keep the issued handle until login is cleared so a failed claim can never fall back to reauthentication.
            $session->setPendingKeyEnvelope(null);
            $this->cookie('', 1);
        }

        return [
            'key' => $key,
            'revision' => $payload['revision'],
            'enrollment' => $payload['enrollment'],
            'set' => $payload['set'],
            'issued' => $payload['issued'],
            'wrapper' => $payload['wrapper'] ?? null,
            'temporaryGrant' => $payload['temporaryGrant'] ?? null,
            'ldapIdentity' => $payload['ldapIdentity'] ?? null,
        ];
    }

    public function revalidate(PendingLogin $pending, string $revision): UserDto
    {
        $user = $this->currentUser($pending->userId);
        if ($user->isDisabled || $user->isChangePass || !hash_equals($revision, $this->revision($user, $pending->provider))) {
            throw self::denied();
        }

        return $user;
    }

    /** @param array{login:string,dn:string,directoryId?:string}|null $identity */
    public function verifyEnrollmentProvider(PendingLogin $pending, ?array $identity): void
    {
        if ($pending->provider === AuthType::Ldap
            && (!isset($identity['directoryId'])
                || $this->ldap?->isEligible($identity['login'], $identity['dn'], $identity['directoryId']) !== true)
        ) {
            throw self::denied();
        }
    }

    public function cancel(Session $session): void
    {
        if (($handle = $session->getPendingKeyHandle()) !== null) {
            try {
                if ($handle !== 'session') {
                    $this->store?->cancel($handle);
                }
            } finally {
                $this->cookie('', 1);
            }
        }
    }

    public function persist(TotpRecoveryVersion $version, callable $persist): LoginResponseDto
    {
        return $this->state->withSignInState($version, $persist);
    }

    public function establish(UserDto $user): LoginResponseDto
    {
        return $this->login->establishUserSession($user, updateLastLogin: false);
    }

    public function verifyTemporaryGrant(?string $grant): void
    {
        if ($grant !== null && $grant !== $this->temporaryMasterPass->activeGrant()) {
            throw self::denied();
        }
    }

    /** @param array{pass:string,key:string} $wrapper */
    public function persistEnrollmentWrapper(UserDto $expected, array $wrapper, ?string $grant): void
    {
        $this->verifyTemporaryGrant($grant);
        $this->userMasterPass->persistPreparedWrapper($expected, $wrapper['pass'], $wrapper['key']);
        $this->events->notify('login.masterPass', new Event($this, EventMessage::build()->addDescription(__u('Master password updated'))));
    }

    public function recordSuccess(int $userId): void
    {
        try {
            $this->users->updateLastLoginById($userId);
            $this->events->notify('login.finish', new Event($this));
        } catch (\Throwable) {
            \SP\logger('Unable to record completed sign-in', 'WARNING');
        }
    }

    private function currentUser(int $id): UserDto
    {
        return UserDto::fromModel($this->users->getById($id));
    }

    private function revision(UserDto $user, AuthType $provider): string
    {
        $config = $this->config->getConfigData();
        if ($provider === AuthType::Ldap && !$config->isLdapEnabled()) {
            throw self::denied();
        }
        $ldap = $provider === AuthType::Ldap ? [
            $config->getLdapServer(), $config->getLdapBase(), $config->getLdapGroup(),
            $config->getLdapBindUser(), $config->getLdapBindPass(),
            $config->getLdapType(), $config->isLdapTlsEnabled(), $config->isLdapDatabaseEnabled(),
            $config->getLdapFilterUserObject(), $config->getLdapFilterGroupObject(),
            $config->getLdapFilterUserAttributes(), $config->getLdapFilterGroupAttributes(),
        ] : [];
        $browserIdentity = $provider === AuthType::Browser
            ? [$this->request->getServer('PHP_AUTH_USER'), $this->request->getServer('REMOTE_USER')]
            : [];

        // The digest is carried inside the sealed payload and never enters session state.
        return hash('sha256', serialize([
            $user->id, $user->login, $user->ssoLogin, $user->pass, $user->hashSalt, $user->mPass, $user->mKey, $user->lastUpdateMPass,
            $user->isDisabled, $user->isChangePass, $user->isChangedPass, $user->isLdap,
            $config->isAuthBasicEnabled(), $config->isAuthBasicAutoLoginEnabled(), $config->getAuthBasicDomain(),
            $config->isLdapEnabled(), $ldap, $browserIdentity,
        ]));
    }

    private function binding(Session $session, PendingLogin $pending, #[\SensitiveParameter] string $credential): string
    {
        return hash('sha256', serialize([
            'web-sign-in-challenge', session_id(), $pending->userId, $pending->provider->value,
            $pending->step->name, $session->getTotpSessionGeneration(),
            $session->getTotpPolicySessionGeneration(), $credential,
        ]));
    }

    public static function cookieName(): string
    {
        return '__Secure-' . session_name() . '-pending-totp';
    }

    private function cookie(#[\SensitiveParameter] string $credential, int $expires): bool
    {
        $write = $this->cookieWriter ?? setcookie(...);

        return !headers_sent() && $write(self::cookieName(), $credential, [
            'path' => session_get_cookie_params()['path'],
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
            'expires' => $expires,
        ]);
    }

    private static function denied(): SPException
    {
        return SPException::error(__u('Sign-in challenge unavailable. Sign in again.'));
    }
}
