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

namespace SP\Modules\Web\Controllers\Eventlog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Security\Models\Eventlog;
use SP\Domain\Security\Ports\EventlogService;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration tests for the event log area.
 */
#[Group('integration')]
final class EventlogTest extends IntegrationTestCase
{
    private bool $demo = false;

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), ['isDemoEnabled' => $this->demo]);
    }

    public static function descriptionCases(): iterable
    {
        $literal = 'R&D &amp; <em>sample</em> "quoted"';
        yield 'initial grid' => ['index', $literal . ";;next\nlast", [$literal, 'next', 'last']];
        yield 'refreshed grid' => ['search', $literal . ';;next', [$literal, 'next']];
        yield 'demo masking' => ['search', 'From 192.0.2.7 & Co', ['From *.*.*.* & Co'], true];
        yield 'SQL layout' => ['index', 'SQL SELECT a,b FROM t', ['SQL ', 'SELECT a,', 'b ', 'FROM t']];
        yield 'blank' => ['search', null, []];
        $prefix = str_repeat('a', 99);
        yield 'Unicode wrap' => ['search', $prefix . 'é&', [$prefix . 'é', '&']];
    }

    #[Test]
    #[DataProvider('descriptionCases')]
    public function rendersDescriptionAsText(string $action, ?string $description, array $lines, bool $demo = false): void
    {
        $this->demo = $demo;
        $service = self::createStub(EventlogService::class);
        $service->method('search')->willReturn(QueryResult::withTotalNumRows([
            new Eventlog(['id' => 81, 'date' => 1700000000, 'action' => 'audit.read', 'description' => $description]),
        ], 1));

        ob_start();
        $this->runRoute('get', 'eventlog/' . $action, [EventlogService::class => $service]);
        $html = ob_get_clean();
        if ($action === 'search') {
            $response = json_decode($html, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $response['status']);
            $html = $response['data']['html'];
        }

        $grid = new Crawler($html);
        $row = '//tbody/tr[@data-item-id="81"]';
        self::assertSame('audit.read', $grid->filterXPath($row . '/td[4]')->text());
        $cell = $grid->filterXPath($row . '/td[7]');
        if (!$lines) {
            self::assertSame("\u{00a0}", $cell->getNode(0)->textContent);
            return;
        }
        self::assertSame(implode('', $lines), $cell->getNode(0)->textContent);
        self::assertCount(count($lines) - 1, $cell->children());
        self::assertSame($lines, array_map(
            static fn(string $line): string => html_entity_decode($line, ENT_QUOTES, 'UTF-8'),
            explode('<br>', $cell->html())
        ));
    }

    #[Test]
    #[BodyChecker('checkIndex')]
    public function index(): void
    {
        $this->runRoute('get', 'eventlog/index');
    }

    #[Test]
    #[BodyChecker('checkSearch')]
    public function search(): void
    {
        $this->runRoute('get', 'eventlog/search');
    }

    #[Test]
    #[BodyChecker('checkClear')]
    public function clear(): void
    {
        $this->runRoute('get', 'eventlog/clear');
    }

    public function checkIndex(string $output): void
    {
        $page = new Crawler($output);
        self::assertSame('Event Log', $page->filterXPath('//h5[@class="datagrid-header-title"]')->text());
        self::assertCount(1, $page->filterXPath('//div[@id="data-table-tblEventLog"]//tbody[@id="data-rows-tblEventLog"]'));
        self::assertCount(1, $page->filterXPath(
            '//form[@data-target="#data-table-tblEventLog" and @data-onsubmit="appMgmt/search"'
            . ' and @data-action-route="' . AclActionsInterface::EVENTLOG_SEARCH . '"]//input[@name="search"]'
        ));
    }

    public function checkSearch(string $output): void
    {
        $response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        self::assertNotEmpty($response['data']['html']);
    }

    public function checkClear(string $output): void
    {
        $response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        self::assertSame('Event log cleared. Valid offline TOTP reset receipts are kept.', $response['description']);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function runRoute(string $method, string $route, array $definitions = []): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest($method, 'index.php', ['r' => $route]),
            $definitions
        );

        IntegrationTestCase::runApp($container);
    }
}
