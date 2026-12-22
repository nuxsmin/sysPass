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

use Latte\Engine;
use Latte\Sandbox\SecurityPolicy;
use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Core\Bootstrap\ProcessEnvironment;
use SP\Core\Context\Session;
use SP\Core\Crypt\Csrf;
use SP\Domain\Account\Ports\AccountHistoryRepository;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\Bootstrap\BootstrapInterface;
use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Html\Ports\CssMinifyService;
use SP\Domain\Html\Ports\JsMinifyService;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use Psr\Container\ContainerInterface;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Infrastructure\File\FileCache;
use SP\Infrastructure\File\FileSystem;
use SP\Modules\Web\Bootstrap;
use SP\Modules\Web\Controllers\Login\LocalTotpChallenge;
use SP\Modules\Web\Controllers\Login\LogoutController;
use SP\Modules\Web\Controllers\Login\PendingLoginPolicy;
use SP\Modules\Web\Controllers\Login\RecoveryPendingLoginPolicy;
use SP\Modules\Web\Controllers\Login\TotpManagementOptions;
use SP\Modules\Web\Controllers\Login\WebLoginSession;
use SP\Modules\Web\Controllers\Login\WebTotpRecovery;
use SP\Modules\Web\Presenters\Helpers\Account\AccountHistoryHelper;
use SP\Modules\Web\Presenters\Helpers\Account\AccountSearchData;
use SP\Modules\Web\Controllers\Resource\CssController;
use SP\Modules\Web\Controllers\Resource\JsController;
use SP\Modules\Web\Init;
use SP\Modules\Web\Mvc\View\LatteExtension;

use function DI\add;
use function DI\autowire;
use function DI\factory;
use function DI\get;

return [
    'paths' => add([
                       [Path::VIEW, FileSystem::buildPath(__DIR__, 'themes')],
                       [Path::PLUGINS, FileSystem::buildPath(__DIR__, 'plugins')],
                   ]),
    BootstrapInterface::class => autowire(Bootstrap::class),
    'latteRelease' => Version::getVersionStringNormalized(),
    Engine::class => factory(static function (PathsContext $paths, string $release): Engine {
        $cache = FileSystem::buildPath(\SP\getFromEnv('CACHE_PATH', $paths[Path::CACHE]), 'latte', $release);
        if (!is_dir($cache) && !@mkdir($cache, 0750, true) && !is_dir($cache)) {
            throw new RuntimeException('Unable to create the Latte cache directory.');
        }

        $policy = (new SecurityPolicy())
            ->allowTags(['=', 'if', 'foreach'])
            ->allowFunctions(['__']);

        return (new Engine())
            ->addExtension(new LatteExtension($release))
            ->setPolicy($policy)
            ->setSandboxMode(true)
            ->setCacheDirectory($cache)
            ->setAutoRefresh(defined('DEBUG') && DEBUG);
    })->parameter('release', get('latteRelease')),
    ModuleInterface::class => autowire(Init::class)
        ->constructorParameter('sessionHandler', get(SessionHandlerInterface::class))
        ->constructorParameter('totpRecoveryEnabled', get('webTotpRecoveryEnabled')),
    CssController::class => autowire(
        CssController::class
    )->constructorParameter('minify', get(CssMinifyService::class)),
    JsController::class => autowire(
        JsController::class
    )->constructorParameter('minify', get(JsMinifyService::class)),
    Context::class => factory(
        static function () {
            return new Session();
        }
    ),
    SessionContext::class => get(Context::class),
    'webTotpRecoveryEnabled' => true,
    // Keep existing sign-in requirements independent of optional self-enrollment.
    'webTotpSelfEnrollmentEnabled' => factory([ProcessEnvironment::class, 'boolean'])
        ->parameter('name', 'SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED')
        ->parameter('default', true),
    'totpLdapEligibility' => factory(static fn(ConfigDataInterface $config, ContainerInterface $container) =>
        $config->isLdapEnabled() ? $container->get(LdapAuthService::class) : null),
    LocalTotpChallenge::class => autowire()->constructorParameter('ldap', get('totpLdapEligibility')),
    'sessionTotpHandoff' => autowire(LocalTotpChallenge::class)
        ->constructorParameter('store', null)
        ->constructorParameter('ldap', get('totpLdapEligibility')),
    'uatLocalTotpChallenge' => get('sessionTotpHandoff'),
    PendingLoginPolicy::class => autowire(RecoveryPendingLoginPolicy::class)
        ->constructorParameter('enabled', get('webTotpRecoveryEnabled')),
    TotpManagementOptions::class => autowire()
        ->constructorParameter('enabled', get('webTotpRecoveryEnabled'))
        ->constructorParameter('selfEnrollmentEnabled', get('webTotpSelfEnrollmentEnabled')),
    WebTotpRecovery::class => autowire()
        ->constructorParameter('enabled', get('webTotpRecoveryEnabled'))
        ->constructorParameter('selfEnrollmentEnabled', get('webTotpSelfEnrollmentEnabled'))
        ->constructorParameter('localChallenge', get('uatLocalTotpChallenge')),
    LogoutController::class => autowire()
        ->constructorParameter('localChallenge', get('uatLocalTotpChallenge')),
    WebLoginSession::class => autowire(WebLoginSession::class)
        ->constructorParameter('policy', get(PendingLoginPolicy::class))
        ->constructorParameter('totpRecoveryEnabled', get('webTotpRecoveryEnabled'))
        ->constructorParameter('totpState', get(WebTotpRecoveryRepository::class))
        ->constructorParameter('totpPolicy', get(TotpPolicyRepository::class))
        ->constructorParameter('csrf', get(CsrfHandler::class))
        ->constructorParameter('localChallenge', get('uatLocalTotpChallenge')),
    CsrfHandler::class => autowire(Csrf::class)
        ->constructorParameter('context', get(Context::class)),
    AccountHistoryHelper::class => autowire(AccountHistoryHelper::class)
        ->constructorParameter('accountRepository', get(AccountRepository::class))
        ->constructorParameter('accountHistoryRepository', get(AccountHistoryRepository::class)),
    AccountSearchData::class => autowire(AccountSearchData::class)
        ->constructorParameter(
            'fileCache',
            factory(static function (PathsContext $pathsContext) {
                return new FileCache(
                    FileSystem::buildPath($pathsContext[Path::CACHE], 'colors.cache')
                );
            })
        )
];
