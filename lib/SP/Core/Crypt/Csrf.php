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

namespace SP\Core\Crypt;

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;

use function SP\logger;

/**
 * Class Csrf
 */
final readonly class Csrf implements CsrfHandler
{

    private const SESSION_TOKEN_PREFIX = 'v2.';

    public function __construct(
        private SessionContext      $context,
        private RequestService      $request,
        private ConfigDataInterface $configData
    ) {
    }

    /**
     * Check for CSRF token on POST requests
     */
    public function check(): bool
    {
        $method = $this->request->getMethod();
        $with = $this->request->getHeader('X-Requested-With');

        if ($this->context->isLoggedIn()
            && ($expected = $this->context->getCSRF()) !== null
            && ($method === Method::POST
                || ($method === Method::GET && $with === 'XMLHttpRequest'))
        ) {
            $token = $this->request->getHeader('X-CSRF');

            if (empty($token)
                || !$this->matchesToken($expected, $token)
            ) {
                logger('Invalid CSRF token', 'ERROR');

                return false;
            }

            logger('CSRF token OK');
        }

        return true;
    }

    public function checkProtectedGet(): bool
    {
        if (!$this->context->isLoggedIn() || !$this->context->getAuthCompleted()) {
            return true;
        }

        $expected = $this->context->getCSRF();
        $token = $this->request->getHeader('X-CSRF');

        return $expected !== null && $this->isSessionToken($expected) && hash_equals($expected, $token);
    }

    private function matchesToken(string $expected, string $token): bool
    {
        if ($this->isSessionToken($expected)) {
            return hash_equals($expected, $token);
        }

        return Hash::checkMessage($this->getKey(), $this->configData->getPasswordSalt(), $token)
            && hash_equals($expected, $token);
    }

    private function isSessionToken(?string $token): bool
    {
        return $token !== null && str_starts_with($token, self::SESSION_TOKEN_PREFIX);
    }

    /**
     * Devolver la llave de cifrado para los datos de la cookie
     */
    private function getKey(): string
    {
        return sha1(sprintf("%s%s", $this->request->getHeader('User-Agent'), $this->request->getClientAddress()));
    }

    /**
     * Initialize the CSRF key
     */
    public function initialize(bool $renewLegacy = false): void
    {
        if (!$this->context->isLoggedIn()) {
            return;
        }

        $token = $this->context->getCSRF();
        if ($token === null || ($renewLegacy && !$this->isSessionToken($token))) {
            $this->context->setCSRF(self::SESSION_TOKEN_PREFIX . bin2hex(random_bytes(32)));
        }
    }
}
