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

namespace SP\Domain\Common\Providers;

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Http\Ports\RequestService;

/**
 * Class Http
 */
final class Http
{
    /**
     * Comprobar y forzar (si es necesario) la conexión HTTPS
     */
    public static function checkHttps(ConfigDataInterface $configData, RequestService $request): void
    {
        if ($configData->isHttpsEnabled() && !$request->isHttps()) {
            $serverPort = $request->getServerPort();

            $port = $serverPort !== 443 ? ':'.$serverPort : '';
            $host = str_replace('http', 'https', $request->getHttpHost());

            header(
                sprintf(
                    'Location: %s%s%s',
                    $host,
                    $port,
                    $request->getServer('REQUEST_URI')
                )
            );
        }
    }

    public static function getHttpsRedirectUrl(RequestService $request, ?string $applicationUrl): ?string
    {
        $authority = $request->getServer('HTTP_HOST');
        $hasApplicationUrl = $applicationUrl !== null && $applicationUrl !== '';
        $source = parse_url($hasApplicationUrl ? $applicationUrl : 'http://' . $authority);
        $host = $source['host'] ?? '';
        $port = $source['port'] ?? null;
        $scheme = strtolower($source['scheme'] ?? '');
        $target = $request->getServer('REQUEST_URI');

        if (!in_array($scheme, ['http', 'https'], true)
            || (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !(str_starts_with($host, '[')
                    && str_ends_with($host, ']')
                    && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)))
            || isset($source['user']) || isset($source['pass'])
            || (!$hasApplicationUrl && $authority !== $host . ($port === null ? '' : ':' . $port))
            || $port === 0
            || !str_starts_with($target, '/')
            || preg_match('/[\x00-\x20\x7f]/', $target)
        ) {
            return null;
        }

        $httpsPort = $port === null || $port === 443 || ($scheme === 'http' && $port === 80)
            ? ''
            : ':' . $port;
        $basePath = $hasApplicationUrl ? rtrim($source['path'] ?? '', '/') : '';
        $requestPath = explode('?', $target, 2)[0];

        // A reverse proxy may strip the configured mount path before forwarding.
        if ($basePath !== '' && $requestPath !== $basePath && !str_starts_with($requestPath, $basePath . '/')) {
            $target = $basePath . $target;
        }

        return 'https://' . $host . $httpsPort . $target;
    }
}
