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

namespace SP\Tests\Modules\Web\Controllers\SecurityManager;

use Error;
use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use SP\Core\Acl\Acl;
use SP\Core\Events\EventDispatcher;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Security\Models\Eventlog;
use SP\Domain\Security\Models\Track;
use SP\Domain\Security\Ports\EventlogService;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\factory;

/**
 * Boundary & HTTP dispatch characterization tests for SecurityManager, Eventlog, and Track controllers:
 * - Anonymous & incomplete-session rejection across eventlog/*, track/*, securityManager/index
 * - Real Acl gating on eventlog/{index,search} and track/{search,unlock,clear}
 * - Eventlog\ClearController missing EVENTLOG_CLEAR ACL check (any logged-in user can clear)
 * - ClearEventlogUseCase & ClearTracksUseCase emitting audit events & OK responses even when clear() returns false
 * - SecurityManager\IndexController lacking direct SECURITY_MANAGE check and hiding EventLog tab when isLogEnabled=false
 * - Track\UnlockController catching only Exception so Error (e.g. QueryFactory::COMMON Update::limit()) returns HTTP 500
 */
#[Group('integration')]
final class SecurityOperationsBoundaryTest extends IntegrationTestCase
{
    private bool $sessionLoggedIn = true;
    private bool $sessionAuthCompleted = true;
    private ?UserDto $sessionUser = null;
    private ?ProfileData $sessionProfile = null;
    private array $configOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionLoggedIn = true;
        $this->sessionAuthCompleted = true;
        $this->sessionUser = $this->makeUserDto(1, false);
        $this->sessionProfile = (new ProfileData())->setEvl(true)->setMgmUsers(true);
        $this->configOverrides = [
            'isLogEnabled' => true,
            'getAccountCount' => 10,
        ];
    }

    public static function securityRoutesProvider(): array
    {
        return [
            'securityManager/index' => ['get', 'securityManager/index'],
            'eventlog/index' => ['get', 'eventlog/index'],
            'eventlog/search' => ['get', 'eventlog/search'],
            'eventlog/clear' => ['post', 'eventlog/clear'],
            'track/search' => ['get', 'track/search'],
            'GET track/unlock/1' => ['get', 'track/unlock/1'],
            'track/unlock/1' => ['post', 'track/unlock/1'],
            'track/clear' => ['post', 'track/clear'],
        ];
    }

    #[Test]
    #[DataProvider('securityRoutesProvider')]
    public function anonymousAndIncompleteSessionsAreBlockedAcrossSecurityRoutes(string $method, string $route): void
    {
        foreach ([false, true] as $loggedIn) {
            $this->sessionLoggedIn = $loggedIn;
            $this->sessionAuthCompleted = false;

            $eventlog = $this->createMock(EventlogService::class);
            $eventlog->expects(self::never())->method('search');
            $eventlog->expects(self::never())->method('clear');

            $track = $this->createMock(TrackService::class);
            $track->expects(self::never())->method('search');
            $track->expects(self::never())->method('unlock');
            $track->expects(self::never())->method('clear');

            $result = $this->dispatchWeb($method, $route, $method === 'post' ? ['sk' => 'csrf-token-test'] : [], [
                EventlogService::class => $eventlog,
                TrackService::class => $track,
            ]);

            self::assertSame('', $result['body']);
        }
    }

    #[Test]
    public function unprivilegedUserIsDeniedEventlogIndexSearchAndTrackActionsUnderRealAcl(): void
    {
        $this->sessionUser = $this->makeUserDto(20, false);
        $this->sessionProfile = new ProfileData();

        $eventlog = $this->createMock(EventlogService::class);
        $eventlog->expects(self::never())->method('search');

        $track = $this->createMock(TrackService::class);
        $track->expects(self::never())->method('search');
        $track->expects(self::never())->method('unlock');
        $track->expects(self::never())->method('clear');

        $indexResult = $this->dispatchWeb('get', 'eventlog/index', [], [
            EventlogService::class => $eventlog,
            TrackService::class => $track,
        ]);
        self::assertStringContainsString('You don\'t have permission to do this operation', $indexResult['body']);

        foreach (
            [
                ['get', 'eventlog/search'],
                ['get', 'track/search'],
                ['post', 'track/unlock/1'],
                ['post', 'track/clear'],
            ] as [$method, $route]
        ) {
            $result = $this->dispatchWeb($method, $route, $method === 'post' ? ['sk' => 'csrf-token-test'] : [], [
                EventlogService::class => $eventlog,
                TrackService::class => $track,
            ]);

            $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $json['status'] ?? null, $route);
            self::assertSame('You don\'t have permission to do this operation', $json['description'] ?? null, $route);
        }
    }

    #[Test]
    #[DataProvider('trackSearchAccessCases')]
    public function trackSearchRequiresCompleteSessionAndManageUsersPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageUsers,
        array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);

        $track = $this->createMock(TrackService::class);
        $track->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'track/search',
            overrides: [TrackService::class => $track],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame($expectedError, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public static function trackSearchAccessCases(): array
    {
        $sessionError = [
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ];

        return [
            'anonymous' => [false, false, true, $sessionError],
            'incomplete session' => [true, false, true, $sessionError],
            'unprivileged' => [true, true, false, [
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ]],
        ];
    }

    #[Test]
    public function manageUsersProfileCanSearchAndSeeTheReturnedTrack(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $record = new Track(['id' => 42, 'source' => 'synthetic-track-source', 'userId' => 17]);
        $track = $this->createMock(TrackService::class);
        $track->expects(self::once())
            ->method('search')
            ->with(new ItemSearchDto('synthetic', 2, 2))
            ->willReturn(QueryResult::withTotalNumRows([$record], 3));

        $result = $this->dispatchWeb(
            'get',
            'track/search',
            overrides: [TrackService::class => $track],
            query: ['search' => 'synthetic', 'start' => '2', 'count' => '2'],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);
        $rows = (new Crawler($html))->filterXPath('//tbody[@id="data-rows-tblTracks"]/tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('42', $rows->attr('data-item-id'));
        self::assertStringContainsString('synthetic-track-source', $rows->text());
    }

    #[Test]
    public function authorizedEventlogSearchRendersTheReturnedEvent(): void
    {
        $event = new Eventlog([
            'id' => 42,
            'date' => 1527720053,
            'level' => 'INFO',
            'action' => 'fixture.eventlog.search',
            'login' => 'fixture-log-user',
            'ipAddress' => '192.0.2.42',
            'description' => 'Synthetic event log search result',
        ]);
        $eventlog = $this->createMock(EventlogService::class);
        $eventlog->expects(self::once())
            ->method('search')
            ->with(new ItemSearchDto('fixture', 0, 10))
            ->willReturn(QueryResult::withTotalNumRows([$event], 1));

        $result = $this->dispatchWeb('get', 'eventlog/search', [], [
            EventlogService::class => $eventlog,
        ], ['search' => 'fixture']);

        self::assertSame(200, $result['code']);
        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status']);
        self::assertIsString($json['data']['html']);
        self::assertStringContainsString('tblEventLog', $json['data']['html']);
        self::assertStringContainsString('fixture.eventlog.search', $json['data']['html']);
        self::assertStringContainsString('fixture-log-user', $json['data']['html']);
        self::assertStringContainsString('Synthetic event log search result', $json['data']['html']);
    }

    #[Test]
    public function eventlogClearLacksAclCheckAndPermitsBlankProfileUserAndEmptyNoOp(): void
    {
        $this->sessionUser = $this->makeUserDto(20, false);
        $this->sessionProfile = new ProfileData(); // isEvl=false, isAdminApp=false

        $eventlog = $this->createMock(EventlogService::class);
        $eventlog->expects(self::once())->method('clear')->willReturn(false);

        $emitted = [];
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('notify')->willReturnCallback(static function (string $eventName) use (&$emitted): void {
            $emitted[] = $eventName;
        });

        $result = $this->dispatchWeb('post', 'eventlog/clear', ['sk' => 'csrf-token-test'], [
            EventlogService::class => $eventlog,
            EventDispatcherInterface::class => $dispatcher,
        ]);

        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status'] ?? null);
        self::assertSame('Event log cleared. Valid offline TOTP reset receipts are kept.', $json['description'] ?? null);
        self::assertContains('clear.eventlog', $emitted);
    }

    #[Test]
    public function eventlogClearReturnsSuccessAndEmitsAuditForEventlogProfile(): void
    {
        $eventlog = $this->createMock(EventlogService::class);
        $eventlog->expects(self::once())->method('clear')->willReturn(true);

        $emitted = [];
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('notify')->willReturnCallback(static function (string $eventName) use (&$emitted): void {
            $emitted[] = $eventName;
        });

        $result = $this->dispatchWeb('post', 'eventlog/clear', ['sk' => 'csrf-token-test'], [
            EventlogService::class => $eventlog,
            EventDispatcherInterface::class => $dispatcher,
        ]);

        self::assertSame(200, $result['code']);
        self::assertSame(
            [
                'status' => 'OK',
                'description' => 'Event log cleared. Valid offline TOTP reset receipts are kept.',
                'data' => null,
            ],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertContains('clear.eventlog', $emitted);
    }

    #[Test]
    public function trackClearWithEmptyTableStillEmitsAuditEventAndReturnsOk(): void
    {
        $this->sessionUser = $this->makeUserDto(21, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        $track = $this->createMock(TrackService::class);
        $track->expects(self::once())->method('clear')->willReturn(false);

        $emitted = [];
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('notify')->willReturnCallback(static function (string $eventName) use (&$emitted): void {
            $emitted[] = $eventName;
        });

        $result = $this->dispatchWeb('post', 'track/clear', ['sk' => 'csrf-token-test'], [
            TrackService::class => $track,
            EventDispatcherInterface::class => $dispatcher,
        ]);

        self::assertSame(200, $result['code']);
        self::assertSame(
            [
                'status' => 'OK',
                'description' => 'Tracks cleared out',
                'data' => null,
            ],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertContains('clear.track', $emitted);
    }

    #[Test]
    public function trackUnlockMapsNotFoundToErrorJsonAndLetsPhpErrorBubbleToHttp500(): void
    {
        $this->sessionUser = $this->makeUserDto(21, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        $trackNotFound = $this->createMock(TrackService::class);
        $trackNotFound->expects(self::once())
            ->method('unlock')
            ->with(999)
            ->willThrowException(NoSuchItemException::info('Track not found'));

        $notFoundResult = $this->dispatchWeb('post', 'track/unlock/999', ['sk' => 'csrf-token-test'], [
            TrackService::class => $trackNotFound,
        ]);
        $notFoundJson = json_decode($notFoundResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $notFoundJson['status'] ?? null);
        self::assertSame('Track not found', $notFoundJson['description'] ?? null);

        $trackError = $this->createMock(TrackService::class);
        $trackError->expects(self::once())
            ->method('unlock')
            ->with(1)
            ->willThrowException(new Error('Call to undefined method Aura\SqlQuery\Common\Update::limit()'));

        $errorResult = $this->dispatchWeb('post', 'track/unlock/1', ['sk' => 'csrf-token-test'], [
            TrackService::class => $trackError,
        ]);
        self::assertSame(500, $errorResult['code']);
        $errorJson = json_decode($errorResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $errorJson['status'] ?? null);
        self::assertSame('Internal error', $errorJson['description'] ?? null);
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete session')]
    public function securityManagerIndexRequiresCompletedSession(bool $loggedIn): void
    {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = false;
        $eventlog = $this->createMock(EventlogService::class);
        $eventlog->expects(self::never())->method('search');
        $track = $this->createMock(TrackService::class);
        $track->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'securityManager/index',
            overrides: [EventlogService::class => $eventlog, TrackService::class => $track],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([[], true, false, []], 'no grants')]
    #[TestWith([['evl' => true], true, false, ['tblEventLog']], 'event log grant')]
    #[TestWith([['evl' => true], false, false, []], 'event log disabled')]
    #[TestWith([['mgmUsers' => true], true, false, ['tblTracks']], 'user management grant')]
    #[TestWith([['evl' => true, 'mgmUsers' => true], true, false, ['tblEventLog', 'tblTracks']], 'both grants')]
    #[TestWith([[], true, true, ['tblEventLog', 'tblTracks']], 'application administrator')]
    #[TestWith([[], false, true, ['tblTracks']], 'application administrator with logging disabled')]
    public function securityManagerIndexRespectsTabPermissionsAndLogEnabledFlag(
        array $grants,
        bool $logEnabled,
        bool $isAdminApp,
        array $expectedGrids
    ): void {
        $this->sessionUser = $this->makeUserDto(20, $isAdminApp);
        $this->sessionProfile = new ProfileData($grants);
        $this->configOverrides['isLogEnabled'] = $logEnabled;

        $overrides = [];
        foreach (['tblEventLog' => EventlogService::class, 'tblTracks' => TrackService::class] as $grid => $serviceClass) {
            $service = $this->createMock($serviceClass);
            if (in_array($grid, $expectedGrids, true)) {
                $service->expects(self::once())
                    ->method('search')
                    ->with(new ItemSearchDto(null, 0, 10))
                    ->willReturn(QueryResult::withTotalNumRows([]));
            } else {
                $service->expects(self::never())->method('search');
            }
            $overrides[$serviceClass] = $service;
        }

        $result = $this->dispatchWeb('get', 'securityManager/index', overrides: $overrides);

        self::assertSame(200, $result['code']);
        $html = new Crawler($result['body']);
        $grids = $html->filterXPath(
            '//div[@role="tabpanel" and @data-tab-route="securityManager/index"]//div[starts-with(@id, "data-table-")]'
        )->extract(['id']);
        self::assertSame(array_map(static fn(string $id): string => 'data-table-' . $id, $expectedGrids), $grids);
        if ($expectedGrids === []) {
            self::assertStringContainsString('No sections available', $html->text());
        }
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->configOverrides);
    }

    private function makeUserDto(int $id, bool $isAdminApp): UserDto
    {
        return new UserDto(
            id: $id,
            login: 'user_' . $id,
            userGroupId: 1,
            userGroupName: 'Admins',
            userProfileId: 1,
            isAdminApp: $isAdminApp,
            lastUpdateMPass: 1000
        );
    }

    /**
     * @param array<string, mixed> $post
     * @param array<class-string, mixed> $overrides
     * @param array<string, mixed> $query
     * @param array<string, mixed> $server
     * @return array{body: string, code: int}
     */
    private function dispatchWeb(
        string $method,
        string $route,
        array $post = [],
        array $overrides = [],
        array $query = [],
        array $server = []
    ): array {
        $request = IntegrationTestCase::buildRequest(
            $method,
            'index.php',
            ['r' => $route] + $query,
            $post,
            server: $server
        );

        $user = $this->sessionUser ?? $this->makeUserDto(1, false);
        $profile = $this->sessionProfile ?? new ProfileData();
        $loggedIn = $this->sessionLoggedIn;
        $authCompleted = $this->sessionAuthCompleted;

        $sessionStub = $this->createStub(SessionContext::class);
        $sessionStub->method('isLoggedIn')->willReturn($loggedIn);
        $sessionStub->method('getAuthCompleted')->willReturn($authCompleted);
        $sessionStub->method('getUserData')->willReturn($user);
        $sessionStub->method('getUserProfile')->willReturn($profile);
        $sessionStub->method('getLocale')->willReturn('en_US');
        $sessionStub->method('getCSRF')->willReturn(null);

        $baseOverrides = [
            Context::class => $sessionStub,
            SessionContext::class => $sessionStub,
            AclInterface::class => factory(
                static fn(ContainerInterface $c): Acl => new Acl(
                    $c->get(Context::class),
                    $c->get(EventDispatcherInterface::class),
                    $c->get(ActionsInterface::class)
                )
            ),
            'paths' => \DI\decorate(static function (array $paths): array {
                $paths[] = [
                    \SP\Core\Bootstrap\Path::VIEW,
                    \SP\Infrastructure\File\FileSystem::buildPath(REAL_APP_ROOT, 'app', 'modules', 'web', 'themes'),
                ];

                return $paths;
            }),
        ];

        $container = $this->buildContainer($request, array_merge($baseOverrides, $overrides));

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
            $output = (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        /** @var Response $response */
        $response = $container->get(Response::class);

        return [
            'body' => $output,
            'code' => $response->status()->getCode(),
        ];
    }
}
