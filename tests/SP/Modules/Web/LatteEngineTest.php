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

namespace SP\Tests\Modules\Web;

use Klein\Response;
use Latte\Engine;
use Latte\Loaders\StringLoader;
use Latte\Sandbox\SecurityPolicy;
use Latte\SecurityViolationException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\Exceptions\FileNotFoundException;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Infrastructure\File\FileSystem;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Tests\IntegrationTestCase;

#[Group('integration')]
final class LatteEngineTest extends IntegrationTestCase
{
    private string|false $previousCachePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousCachePath = getenv('CACHE_PATH');
        putenv('CACHE_PATH');
    }

    protected function tearDown(): void
    {
        putenv($this->previousCachePath === false ? 'CACHE_PATH' : 'CACHE_PATH=' . $this->previousCachePath);
        parent::tearDown();
    }

    #[Test]
    public function unknownAreaNeverFallsBackToPhpIncludes(): void
    {
        $root = sys_get_temp_dir() . '/theme-' . bin2hex(random_bytes(6));
        mkdir($root . '/obsolete', recursive: true);
        try {
            file_put_contents($root . '/obsolete/demo.inc', 'stale');
            $theme = self::createConfiguredStub(ThemeInterface::class, ['getViewsPath' => $root]);
            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php'),
                [ThemeInterface::class => $theme],
            );
            $view = $container->get(TemplateInterface::class);
            $this->expectException(FileNotFoundException::class);
            $view->addTemplate('demo', 'obsolete');
            $view->render();
        } finally {
            FileSystem::rmdirRecursive($root);
        }
    }

    #[Test]
    public function webContainerEnablesSandbox(): void
    {
        self::assertInstanceOf(SecurityPolicy::class, $this->engine()->getPolicy(effective: true));
    }

    #[Test]
    #[TestWith(['{include "other.latte"}'])]
    #[TestWith(['{$text|upper}'])]
    #[TestWith(['{$text|noescape}'])]
    #[TestWith(['{=strlen($text)}'])]
    public function disallowedSyntaxFailsAtCompileTime(string $source): void
    {
        $engine = $this->engine()->setLoader(new StringLoader());
        $this->expectException(SecurityViolationException::class);
        $engine->compile($source);
    }

    #[Test]
    #[TestWith(['{$item->getLabel()}'])]
    #[TestWith(['{$item->label}'])]
    public function objectAccessFailsAtRuntime(string $source): void
    {
        $item = new class {
            public string $label = 'example';

            public function getLabel(): string
            {
                return $this->label;
            }
        };
        $engine = $this->engine()->setLoader(new StringLoader());
        $template = $engine->createTemplate($source, ['item' => $item]);
        $this->expectException(SecurityViolationException::class);
        $template->render();
    }

    #[Test]
    public function webRequestEscapesTemplateValuesInContext(): void
    {
        // Substitute only the view for this request, without publishing a proof route.
        $view = self::createStub(TemplateInterface::class);
        $container = $this->buildContainer(
            self::buildRequest('get', '/index.php', ['r' => 'error/index']),
            [TemplateInterface::class => $view]
        );
        $engine = $container->get(Engine::class);
        $view->method('render')->willReturnCallback(static fn(): string => $engine->renderToString(
            __DIR__ . '/fixtures/proof.latte',
            [
                'label' => '<em>A & B</em>',
                'title' => '" onfocus="bad',
                'url' => 'javascript:bad()',
                'value' => '"</script><script>bad()</script>',
            ]
        ));
        ob_start();
        try {
            self::runApp($container);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(200, $container->get(Response::class)->code());
        self::assertStringContainsString('>&lt;em&gt;A &amp; B&lt;/em&gt;</a>', $output);
        self::assertStringContainsString('title="&quot; onfocus=&quot;bad"', $output);
        self::assertStringContainsString('href=""', $output);
        self::assertSame(1, substr_count($output, '</script>'));
        self::assertSame(1, preg_match('~<script>const value = (.*);</script>~', $output, $matches));
        self::assertSame('"</script><script>bad()</script>', json_decode($matches[1], flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function defaultCacheLivesUnderTheApplicationCache(): void
    {
        $engine = $this->engine();
        $template = __DIR__ . '/fixtures/proof.latte';
        $engine->warmupCache($template);
        $file = $engine->getCacheFile($template);
        self::assertSame(APP_ROOT . '/app/cache/latte/' . Version::getVersionStringNormalized(), dirname($file));
        self::assertFileExists($file);
    }

    #[Test]
    public function newReleaseRendersUpdatedTemplateFromAnIsolatedCache(): void
    {
        $root = sys_get_temp_dir() . '/latte-' . bin2hex(random_bytes(6));
        mkdir($root);
        $template = $root . '/sample.latte';
        putenv('CACHE_PATH=' . $root . '/cache');
        try {
            file_put_contents($template, 'first');
            $first = $this->engine('1.0');
            self::assertSame('first', $first->renderToString($template));
            file_put_contents($template, 'second');
            $second = $this->engine('1.1');
            self::assertSame('second', $second->renderToString($template));

            foreach ([[$first, '1.0'], [$second, '1.1']] as [$engine, $release]) {
                $file = $engine->getCacheFile($template);
                self::assertSame($root . '/cache/latte/' . $release, dirname($file));
                self::assertFileExists($file);
            }
            self::assertSame([], glob($root . '/*.php'));
        } finally {
            FileSystem::rmdirRecursive($root);
        }
    }

    #[Test]
    #[TestWith(['install', 'frmInstall'])]
    #[TestWith(['upgrade', 'frmUpgrade'])]
    public function setupPagesCompileWithTheShellInTheReleaseCache(string $area, string $form): void
    {
        $root = sys_get_temp_dir() . '/latte-' . bin2hex(random_bytes(6));
        mkdir($root);
        putenv('CACHE_PATH=' . $root);
        try {
            // Give each render a fresh class key even if an earlier test already rendered the shell.
            $release = Version::getVersionStringNormalized() . '-' . bin2hex(random_bytes(4));
            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php', ['r' => $area . '/index']),
                ['latteRelease' => $release],
            );
            $view = $container->get(TemplateInterface::class);
            $view->setLayout('main');
            $view->addContentTemplate('index', $area);
            self::assertStringContainsString('id="' . $form . '"', $view->render());

            $engine = $container->get(Engine::class);
            foreach ([['_layouts', 'main'], [$area, 'index']] as [$base, $name]) {
                $file = $engine->getCacheFile($container->get(ThemeInterface::class)->getViewsPath() . "/$base/$name.latte");
                self::assertSame($root . '/latte/' . $release, dirname($file));
                self::assertFileExists($file);
            }
        } finally {
            FileSystem::rmdirRecursive($root);
        }
    }

    #[Test]
    public function deploymentWarmsEveryWebTemplateWithoutTouchingPreviousReleases(): void
    {
        $root = sys_get_temp_dir() . '/latte-' . bin2hex(random_bytes(6));
        mkdir($root . '/latte/previous', recursive: true);
        file_put_contents($root . '/latte/previous/sample.php', 'previous');
        putenv('CACHE_PATH=' . $root);
        try {
            [$status, $output] = $this->warmup(APP_ROOT, $root);
            self::assertSame(0, $status, $output);
            $container = $this->buildContainer(self::buildRequest('get', 'index.php'));
            $engine = $container->get(Engine::class);
            $views = $container->get(ThemeInterface::class)->getViewsPath();
            $expected = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views)) as $file) {
                if ($file->getExtension() === 'latte') {
                    $expected[] = $engine->getCacheFile($file->getPathname());
                }
            }
            self::assertNotEmpty($expected);
            $release = $root . '/latte/' . Version::getVersionStringNormalized();
            self::assertEqualsCanonicalizing($expected, glob($release . '/*.php'));
            self::assertSame('previous', file_get_contents($root . '/latte/previous/sample.php'));
        } finally {
            FileSystem::rmdirRecursive($root);
        }
    }

    #[Test]
    public function deploymentFailsIfTheCacheCannotBeCreated(): void
    {
        $blocked = tempnam(sys_get_temp_dir(), 'latte-');
        try {
            [$status, $output] = $this->warmup(APP_ROOT, $blocked);
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('Unable to create the Latte cache directory', $output);
        } finally {
            unlink($blocked);
        }
    }

    #[Test]
    public function deploymentReportsDiscoveryCompilationAndWriteFailures(): void
    {
        $root = sys_get_temp_dir() . '/latte-' . bin2hex(random_bytes(6));
        $web = $root . '/app/modules/web';
        $views = $web . '/themes/material-blue/views';
        mkdir($views, recursive: true);
        try {
            // Stage a minimal release without changing the shipped template tree.
            mkdir($root . '/scripts');
            mkdir($root . '/lib');
            copy(APP_ROOT . '/scripts/warmup-latte.php', $root . '/scripts/warmup-latte.php');
            copy(APP_ROOT . '/app/modules/web/module.php', $web . '/module.php');
            copy(APP_ROOT . '/lib/BaseFunctions.php', $root . '/lib/BaseFunctions.php');
            file_put_contents(
                $root . '/lib/bootstrap.php',
                '<?php require ' . var_export(APP_ROOT . '/lib/bootstrap.php', true) . ';'
            );
            [$status, $output] = $this->warmup($root, '');
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('No Latte templates', $output);

            file_put_contents($views . '/unsafe.latte', '{$text|noescape}');
            [$status, $output] = $this->warmup($root, '');
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('unsafe.latte', $output);
            $release = $root . '/app/cache/latte/' . Version::getVersionStringNormalized();
            self::assertSame([], glob($release . '/*.php'));

            file_put_contents($views . '/unsafe.latte', 'safe');
            [$status, $output] = $this->warmup($root, '');
            self::assertSame(0, $status, $output);
            $files = glob($release . '/*.php');
            self::assertCount(1, $files);
            self::assertSame([], glob($views . '/*.php'));

            // Block Latte's lock even for a privileged test runner.
            unlink($files[0]);
            unlink($files[0] . '.lock');
            mkdir($files[0] . '.lock');
            [$status, $output] = $this->warmup($root, '');
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('Latte warmup failed', $output);
        } finally {
            FileSystem::rmdirRecursive($root);
        }
    }

    /** @return array{int, string} */
    private function warmup(string $root, string $cache): array
    {
        $process = proc_open(
            [PHP_BINARY, $root . '/scripts/warmup-latte.php'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $root,
            ['CACHE_PATH' => $cache]
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $output];
    }

    private function engine(?string $release = null): Engine
    {
        return $this->buildContainer(
            self::buildRequest('get', 'index.php'),
            $release === null ? [] : ['latteRelease' => $release]
        )->get(Engine::class);
    }
}
