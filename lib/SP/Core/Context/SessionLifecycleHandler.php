<?php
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

declare(strict_types=1);

namespace SP\Core\Context;

use SP\Domain\Core\Exceptions\SPException;

use function SP\__u;
use function SP\logger;

/**
 * Class SessionLifecycleHandler
 */
final class SessionLifecycleHandler
{
    private const DESTROY_TIME_KEY   = 'destroy_time';
    private const SESSION_OPTIONS    = [
        'use_strict_mode' => '1',
        'cookie_lifetime' => '0',
        'use_cookies' => '1',
        'use_only_cookies' => '1',
        'cookie_httponly' => '1',
        'cookie_secure' => '1',
        'cookie_samesite' => 'Strict',
        'use_trans_sid' => '0',
        'cache_limiter' => 'nocache'
    ];
    private const NEW_ID_KEY         = 'new_session_id';
    private const DESTROY_TIMEOUT    = 300;
    private const REGENERATE_TIMEOUT = 120;

    /** @param (\Closure(string, string, array<string, bool|string>): bool)|null $completionCookieWriter */
    public function __construct(private readonly ?\Closure $completionCookieWriter = null)
    {
    }

    public static function completionCookieName(): string
    {
        return '__Secure-' . session_name() . '-completion';
    }

    public function issueCompletionCookie(#[\SensitiveParameter] string $value): bool
    {
        $write = $this->completionCookieWriter ?? setcookie(...);

        return $write(self::completionCookieName(), $value, self::completionCookieOptions());
    }

    public static function retireCompletionCookie(): void
    {
        if (!headers_sent() && isset($_COOKIE[self::completionCookieName()])) {
            setcookie(self::completionCookieName(), '', self::completionCookieOptions() + ['expires' => time() - 42000]);
        }
    }

    /** @return array<string, bool|string> */
    private static function completionCookieOptions(): array
    {
        return [
            'path' => session_get_cookie_params()['path'],
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }

    /**
     * Clean up the session and destroy it
     *
     * @throws SPException
     */
    public static function clean(): void
    {
        self::start();
        self::destroy();
    }

    /**
     * Start a session
     * @throws SPException
     */
    public static function start(): void
    {
        if (session_status() != PHP_SESSION_ACTIVE
            && (headers_sent($filename, $line)
                || !session_start(self::options()))
        ) {
            logger(sprintf('Headers sent in %s:%d file', $filename, $line));

            throw SPException::error(__u('Session cannot be initialized'));
        }

        if (isset($_SESSION[self::DESTROY_TIME_KEY])) {
            if ($_SESSION[self::DESTROY_TIME_KEY] < time() - self::DESTROY_TIMEOUT) {
                session_destroy();
                session_start(self::options());
            }

            if (isset($_SESSION[self::NEW_ID_KEY])) {
                session_commit();
                session_id($_SESSION[self::NEW_ID_KEY]);
                session_start(self::optionsWithoutStrictMode());
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function options(): array
    {
        $options = self::SESSION_OPTIONS;

        if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
            $options['cookie_secure'] = '0';
        }

        return $options;
    }

    /**
     * @return string[]
     */
    private static function optionsWithoutStrictMode(): array
    {
        return array_merge(self::options(), ['use_strict_mode' => '0']);
    }

    public static function destroyIfActive(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::destroy();
        }
    }

    public static function commitChecked(): bool
    {
        // A failed write can report a warning while session_commit() returns true.
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        }, E_WARNING);
        try {
            $saved = session_commit();

            return $saved && !$warned;
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown (A user-defined session save handler can throw.)
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return void
     */
    private static function destroy(): void
    {
        $id = session_id();
        $_SESSION = [];
        self::retireCompletionCookie();

        if (!headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params["path"],
                $params["domain"],
                $params["secure"],
                $params["httponly"]
            );
        }

        if (!session_destroy()) {
            // PHP closes the session even when the handler cannot delete its record.
            if (session_status() !== PHP_SESSION_ACTIVE) {
                if (headers_sent() || session_id($id) === false || !session_start(self::options())) {
                    throw SPException::error(__u('Session cannot be invalidated'));
                }
            }

            $_SESSION = [];
            // PHP can return true from session_commit() after a save-handler write failure.
            $writeWarning = false;
            set_error_handler(static function () use (&$writeWarning): bool {
                $writeWarning = true;

                return true;
            }, E_WARNING);
            try {
                $closed = session_commit();
            } finally {
                restore_error_handler();
            }
            if (!$closed || $writeWarning) {
                throw SPException::error(__u('Session cannot be invalidated'));
            }
        }
    }

    /**
     * Regenerate session ID
     * @throws SPException
     */
    public static function regenerate(): string
    {
        self::start();

        $oldId = session_id();

        if (headers_sent() || !session_regenerate_id(true)
            || session_status() !== PHP_SESSION_ACTIVE || session_id() === '' || session_id() === $oldId
        ) {
            // Recover the handle for the caller's cleanup if PHP closed it on failure.
            if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
                session_id($oldId);
                session_start(self::options());
            }

            throw SPException::error(__u('Session cannot be regenerated'));
        }

        return session_id();
    }

    /**
     * @throws SPException
     */
    public static function restart(): void
    {
        self::start();
        self::destroy();
        self::start();
    }

    public static function needsRegenerate(int $since): bool
    {
        return $since < time() - self::REGENERATE_TIMEOUT;
    }
}
