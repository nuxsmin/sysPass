<?php

/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

declare(strict_types=1);

use Latte\Engine;
use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Core\Definitions\ContainerFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
define('APP_PATH', APP_ROOT . '/app');
const APP_MODULE = 'web';

try {
    require APP_ROOT . '/lib/bootstrap.php';
    require APP_ROOT . '/lib/BaseFunctions.php';
    define('DEBUG', SP\getFromEnv('DEBUG', false));

    // Use the Web definitions without starting a request or compiling the DI container.
    $container = ContainerFactory::createBuilder(APP_ROOT, APP_MODULE, SP\initModule(APP_MODULE))->build();
    $engine = $container->get(Engine::class);
    $views = $container->get(PathsContext::class)[Path::VIEW] . '/material-blue/views';
    $directory = new RecursiveDirectoryIterator($views, FilesystemIterator::SKIP_DOTS);
    $count = 0;
    foreach (new RecursiveIteratorIterator($directory) as $file) {
        if ($file->isFile() && $file->getExtension() === 'latte') {
            $engine->warmupCache($file->getPathname());
            ++$count;
        }
    }
    if ($count === 0) {
        throw new RuntimeException("No Latte templates found in $views.");
    }
    fwrite(STDOUT, "Warmed $count Latte templates.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Latte warmup failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
