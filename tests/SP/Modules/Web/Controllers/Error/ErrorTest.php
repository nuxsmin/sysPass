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

namespace SP\Modules\Web\Controllers\Error;

use Klein\Response;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Core\Context\SessionContext;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration tests for the error area.
 */
#[Group('integration')]
final class ErrorTest extends IntegrationTestCase
{
    private string $locale = 'en_US';

    protected function getContext(): SessionContext|Stub
    {
        $context = parent::getContext();
        $context->method('getLocale')->willReturn($this->locale);

        return $context;
    }

    #[Test]
    public function index(): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', '/index.php', ['r' => 'error/index'])
        );
        $this->dispatch($container);

        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());
        $this->assertFallback($response->body());
    }

    #[Test]
    public function renderFailureUsesStandaloneFallback(): void
    {
        $output = $this->renderFailure();
        $this->assertFallback($output);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function renderFailurePreservesTheActiveLocale(): void
    {
        if (setlocale(LC_MESSAGES, 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }

        $this->locale = 'es_ES';
        $output = $this->renderFailure();
        $dom = new Crawler($output);
        self::assertSame('es', $dom->filterXPath('//html')->attr('lang'), (string)setlocale(LC_MESSAGES, '0'));
        self::assertSame('Error interno | sysPass', $dom->filterXPath('//title')->text());
        self::assertSame('Error interno', $dom->filterXPath('//h1')->text());
        self::assertSame('No se pudo completar la solicitud. Inténtalo de nuevo.', $dom->filterXPath('//p')->text());
        self::assertSame('Continuar a sysPass', $dom->filterXPath('//a')->text());
    }

    private function renderFailure(): string
    {
        $container = $this->buildContainer(
            self::buildRequest('get', '/index.php', ['r' => 'error/index']),
        );
        $container->get(Engine::class)->setLoader(new class extends FileLoader {
            private function fixture(string $file): string
            {
                return str_ends_with($file, '/error/error.latte') ? __DIR__ . '/fixtures/error/error.latte' : $file;
            }

            public function getContent(string $fileName): string
            {
                return parent::getContent($this->fixture($fileName));
            }

            public function getUniqueId(string $file): string
            {
                return parent::getUniqueId($this->fixture($file));
            }
        });
        $output = $this->dispatch($container);

        $response = $container->get(Response::class);
        self::assertSame(500, $response->code());
        self::assertSame('text/html; charset=utf-8', $response->headers()->get('Content-type'));
        self::assertStringStartsWith('<!DOCTYPE html>', ltrim($output));
        self::assertSame(1, substr_count($output, '<!DOCTYPE html>'));
        self::assertStringNotContainsString('synthetic-partial-layout', $output);
        self::assertStringNotContainsString('synthetic-render-detail', $output);
        self::assertStringNotContainsString('ErrorTest', $output);
        self::assertSame($response->body(), $output);
        self::assertCount(0, (new Crawler($output))->filterXPath('//script'));
        return $output;
    }

    private function assertFallback(string $html): void
    {
        $section = (new Crawler($html))->filterXPath('//section[@aria-labelledby="generic-error-title"]');
        self::assertCount(1, $section);
        self::assertSame('Internal error', $section->filterXPath('.//h1[@id="generic-error-title"]')->text());
        self::assertSame('The request could not be completed. Please try again.', $section->filterXPath('.//p')->text());
        self::assertSame('Continue to sysPass', $section->filterXPath('.//a[@href="index.php"]')->text());
    }

    private function dispatch(ContainerInterface $container): string
    {
        ob_start();
        try {
            self::runApp($container);
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    #[Test]
    public function databaseConnection(): void
    {
        $this->checkPage(DatabaseConnectionController::class, 'databaseConnectionAction');
    }

    #[Test]
    public function databaseError(): void
    {
        $this->checkPage(DatabaseErrorController::class, 'databaseErrorAction');
    }

    #[Test]
    public function maintenanceError(): void
    {
        $this->checkPage(MaintenanceErrorController::class, 'maintenanceErrorAction');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function checkPage(string $controller, string $method): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'error/index'])
        );

        $response = $container->get($controller)->{$method}();

        self::assertSame(ResponseStatus::OK, $response->status);
        self::assertNotEmpty($response->subject);
    }
}
