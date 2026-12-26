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

namespace SP\Modules\Web\Controllers\Track;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Security\Models\Track;
use SP\Domain\Security\Ports\TrackService;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration tests for the track area.
 */
#[Group('integration')]
final class TrackTest extends IntegrationTestCase
{
    #[Test]
    #[BodyChecker('checkSearch')]
    public function search(): void
    {
        $this->runRoute('get', 'track/search');
    }

    #[Test]
    #[RunInSeparateProcess]
    #[TestWith(['ca_ES', 'Data de desbloqueig'])]
    #[TestWith(['da', 'Dato for oplåsning'])]
    #[TestWith(['hu_HU', 'Feloldás dátuma'])]
    #[TestWith(['it_IT', 'Data di sblocco'])]
    #[TestWith(['ja_JP', 'ロック解除日時'])]
    #[TestWith(['pl_PL', 'Data odblokowania'])]
    #[TestWith(['pt_BR', 'Data de desbloqueio'])]
    #[TestWith(['ru_RU', 'Дата разблокировки'])]
    public function unlockTimestampHeaderIsLocalized(string $locale, string $expected): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('A non-C locale is required for gettext');
        }
        putenv('LANGUAGE=' . $locale);
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');

        // Keep the selected gettext locale during Web initialization.
        ob_start();
        $this->runRoute('get', 'track/search', [LanguageInterface::class => self::createStub(LanguageInterface::class)]);
        $response = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        $grid = new Crawler($response['data']['html']);
        self::assertSame($expected, $grid->filterXPath('//th[@scope="col"]')->eq(1)->text());
    }

    #[Test]
    public function searchRendersSourceAsLiteralText(): void
    {
        $source = 'Audit &amp; Review <em>sample</em>';
        $trackService = self::createStub(TrackService::class);
        $trackService->method('search')->willReturn(QueryResult::withTotalNumRows([
            new Track(['id' => 81, 'source' => $source, 'tracked' => 1]),
        ], 1));

        ob_start();
        $this->runRoute('get', 'track/search', [TrackService::class => $trackService]);
        $response = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        $grid = new Crawler($response['data']['html']);
        self::assertCount(0, $grid->filterXPath('//table[contains(@class, "mdl-data-table--selectable")]'));
        $cell = $grid->filterXPath('//tbody/tr[@data-item-id="81"]/td[3]');
        self::assertSame($source, $cell->text());
        self::assertCount(0, $cell->children());
    }

    #[Test]
    #[BodyChecker('checkClear')]
    public function clear(): void
    {
        $this->runRoute('post', 'track/clear');
    }

    #[Test]
    #[BodyChecker('checkUnlock')]
    public function unlock(): void
    {
        $trackService = self::createStub(TrackService::class);

        $this->runRoute('post', 'track/unlock/100', [TrackService::class => $trackService]);
    }

    public function checkSearch(string $output): void
    {
        $response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        self::assertArrayHasKey('html', $response['data']);
    }

    public function checkClear(string $output): void
    {
        $response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        self::assertSame('Tracks cleared out', $response['description']);
    }

    public function checkUnlock(string $output): void
    {
        $response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('OK', $response['status']);
        self::assertSame('Track unlocked', $response['description']);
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
