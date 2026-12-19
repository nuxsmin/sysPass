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

namespace SP\Tests\Modules\Web\Controllers\Eventlog;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Log\Providers\DatabaseHandler;
use SP\Tests\DatabaseIntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for the event log area.
 */
#[Group('integration')]
final class EventlogDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';

    #[Test]
    public function throwableWritePreservesHistoryAndStoresOnlyErrorMetadata(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec(
            "INSERT INTO EventLog (date, login, ipAddress, action, description, level)
             VALUES (1700000000, 'previous', '192.0.2.1', 'audit.failure', 'Historical detail', 'ERROR')"
        );
        $read = static fn(): array => $pdo->query('SELECT * FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $read();
        $request = self::createStub(RequestService::class);
        $request->method('getClientAddress')->willReturn('192.0.2.7');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'eventlog/index']),
            [RequestService::class => $request]
        );
        $start = (int)$pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        $container->get(DatabaseHandler::class)->update(
            'audit.failure',
            new Event(SPException::error('messageMarker', 'hintMarker'))
        );

        $after = $read();
        $row = array_pop($after);
        self::assertSame($before, $after);
        self::assertNull($row['description']);
        self::assertSame('audit.failure', $row['action']);
        self::assertSame('ERROR', $row['level']);
        self::assertSame(1, (int)$row['userId']);
        self::assertSame('admin', $row['login']);
        self::assertSame('192.0.2.7', $row['ipAddress']);
        self::assertGreaterThanOrEqual($start, (int)$row['date']);
        self::assertLessThanOrEqual((int)$pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn(), (int)$row['date']);

        $index = $this->dispatch('get', 'eventlog/index');
        $this->assertResponseWasDispatched($index);
        $search = $this->assertJsonOk($this->dispatch('get', 'eventlog/search', ['search' => 'audit.failure']));
        foreach ([$index['body'], $search['data']['html']] as $html) {
            $grid = new Crawler($html);
            $description = $grid->filterXPath('//tbody/tr[@data-item-id="' . $row['id'] . '"]/td[7]');
            self::assertSame("\u{00a0}", $description->getNode(0)->textContent);
            self::assertStringContainsString('Historical detail', $html);
        }

        foreach (['messageMarker', 'hintMarker'] as $term) {
            $result = $this->assertJsonOk($this->dispatch('get', 'eventlog/search', ['search' => $term]));
            self::assertCount(0, (new Crawler($result['data']['html']))->filterXPath('//tbody/tr[@data-item-id]'));
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function indexRendersFixtureEventlogRows(): void
    {
        $result = $this->dispatch('get', 'eventlog/index');

        $this->assertResponseWasDispatched($result);
        self::assertStringContainsString('Event Log', $result['body']);
        self::assertStringContainsString('tblEventLog', $result['body']);
        self::assertStringContainsString('login.session.load', $result['body']);
        self::assertStringContainsString('admin', $result['body']);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function searchFiltersAndHydratesFixtureRows(): void
    {
        $result = $this->dispatch('get', 'eventlog/search', ['search' => 'admin']);

        $json = $this->assertJsonOk($result);

        self::assertNotEmpty($json['data']['html'] ?? null);
        self::assertStringContainsString('tblEventLog', $json['data']['html']);
        self::assertStringContainsString('login.session.load', $json['data']['html']);
        self::assertStringContainsString('admin', $json['data']['html']);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function indexIsDeniedWithoutEventlogAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'eventlog/index',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::EVENTLOG)]
        );

        $this->assertResponseWasDispatched($result);
        self::assertStringContainsString(self::DENIED_MESSAGE, $result['body']);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function searchIsDeniedWithoutEventlogSearchAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'eventlog/search',
            ['search' => 'admin'],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::EVENTLOG_SEARCH)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }
}
