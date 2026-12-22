<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web;

use SP\Core\Context\Session;
use SP\Domain\Auth\Providers\Browser\BrowserAuthService;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Context\SessionContext;

/** Only a fully initialized request may project session data into the shell. */
final class ShellSession
{
    private bool $allowed = false;

    public function __construct(private readonly BrowserAuthService $browser)
    {
    }

    public function authorize(SessionContext $session, ConfigDataInterface $config): void
    {
        $this->allowed = false;
        if (!$session->isLoggedIn()) {
            return;
        }

        if (!self::matches($session, $config, $this->browser)) {
            self::invalidate($session);
            return;
        }

        $this->allowed = true;
    }

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public static function matches(SessionContext $session, ConfigDataInterface $config, BrowserAuthService $browser): bool
    {
        if (!$config->isAuthBasicEnabled()) {
            return true;
        }

        $userData = $session->getUserData();

        if (!empty($userData->login) && $browser->checkServerAuthUser($userData->login) === true) {
            return true;
        }

        return !empty($userData->ssoLogin)
            && $browser->checkServerAuthUser($userData->ssoLogin) === true;
    }

    public static function invalidate(SessionContext $session): void
    {
        if ($session instanceof Session) {
            $session->invalidate();

            return;
        }

        $session->setUserData(null);
        $session->setAuthCompleted(false);
        $session->resetAppStatus();
        $session->resetAccountAcl();
        $session->setLastActivity(0);
    }
}
