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

use Aura\SqlQuery\QueryFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Services\Track as TrackService;
use SP\Domain\User\Models\ProfileData;
use SP\Infrastructure\Security\Repositories\Track as TrackRepository;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP & service characterization tests for Eventlog, Track, and Plugin controllers:
 * - Eventlog\ClearController deleting all 14 EventLog rows for a blank-profile user (missing ACL check)
 * - Track\UnlockController, Plugin\EnableController, Plugin\DisableController, and single Plugin\DeleteController
 *   crashing HTTP 500 JSON via `Common\Update::limit(1)` / `Common\Delete::limit(1)` `Error`
 * - TrackRepository::getTracksForClientFromTime() `->limit(1)` capping attempt count at 1 and disabling lockout delay
 * - Plugin\ResetController deleting `PluginData` while leaving `Plugin.data` untouched, and non-transactional `plugin/delete` batch
 */
#[Group('integration')]
final class SecurityAndPluginDbIntegrationTest extends DatabaseIntegrationTestCase
{
    #[Test]
    public function eventlogClearDeletesAllRowsEvenForBlankProfileUser(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::assertSame(14, (int)$pdo->query('SELECT COUNT(*) FROM EventLog')->fetchColumn());

        $blankContext = $this->createStub(SessionContext::class);
        $blankContext->method('isLoggedIn')->willReturn(true);
        $blankContext->method('getAuthCompleted')->willReturn(true);
        $blankContext->method('getUserData')->willReturn($this->getUserDataDto());
        $blankContext->method('getUserProfile')->willReturn(new ProfileData());
        $blankContext->method('getCSRF')->willReturn(null);

        $result = $this->dispatch(
            'post',
            'eventlog/clear',
            [],
            [],
            [
                Context::class => $blankContext,
                SessionContext::class => $blankContext,
            ]
        );

        $this->assertJsonOk($result, 'Event log cleared. Valid offline TOTP reset receipts are kept.');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM EventLog')->fetchColumn());
    }

    #[Test]
    public function eventlogClearPreservesRowsOnInvalidTokenAndPersistsAuditOnSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readEvents = static fn(): array => $pdo->query('SELECT * FROM EventLog ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        self::assertNotEmpty($readEvents());
        $insertReceipt = $pdo->prepare(
            "INSERT INTO EventLog (date, ipAddress, action, level, description)
             VALUES (0, '', 'totp.reset', 'INFO', :description)"
        );
        $insertReceipt->execute(['description' => json_encode([
            'authorization' => 'master_password',
            'reason' => 'offline_last_administrator_recovery',
            'result' => 'reset_pending',
            'targetUserId' => 1,
            'operationId' => str_repeat('a', 32),
            'caseRevision' => str_repeat('b', 32),
        ], JSON_THROW_ON_ERROR)]);
        $receiptId = $pdo->lastInsertId();
        $before = $readEvents();
        $expectedReceipt = $before[array_key_last($before)];
        self::assertSame($receiptId, (string)$expectedReceipt['id']);

        $token = 'v2.synthetic-eventlog-token';
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
            'getCSRF' => $token,
        ]);
        $configData = self::createConfiguredStub(ConfigDataInterface::class, array_replace(
            $this->getConfigData(),
            ['isLogEnabled' => true, 'getLogEvents' => ['clear.eventlog']]
        ));
        $config = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $configData]);
        $clear = fn(string $requestToken): array => $this->dispatch(
            'post',
            'eventlog/clear',
            [],
            [],
            [
                Context::class => $context,
                SessionContext::class => $context,
                ConfigDataInterface::class => $configData,
                ConfigFileService::class => $config,
            ],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $requestToken]
        );

        $rejected = $clear('v2.synthetic-invalid-token');
        self::assertSame(500, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($before, $readEvents());

        $success = $clear($token);
        self::assertSame(200, $success['code']);
        $this->assertJsonOk($success, 'Event log cleared. Valid offline TOTP reset receipts are kept.');
        $after = $readEvents();
        self::assertCount(2, $after);
        self::assertSame($expectedReceipt, $after[0]);
        self::assertSame('clear.eventlog', $after[1]['action']);
        self::assertSame(1, (int)$after[1]['userId']);
        self::assertSame('admin', $after[1]['login']);
        self::assertSame('INFO', $after[1]['level']);
    }

    #[Test]
    public function trackUnlockGetPreservesRejectedWritesAndPersistsUnlockAudit(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readTracks = static fn(): array => $pdo->query('SELECT * FROM Track ORDER BY id')
            ->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query('SELECT * FROM EventLog ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $before = $readTracks();
        $eventsBefore = $readEvents();
        self::assertArrayHasKey(1, $before);
        self::assertNull($before[1]['timeUnlock']);
        $missingId = (int)array_key_last($before) + 1;

        $configData = self::createConfiguredStub(ConfigDataInterface::class, array_replace(
            $this->getConfigData(),
            ['isLogEnabled' => true, 'getLogEvents' => ['unlock.track']]
        ));
        $config = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $configData]);
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            ConfigDataInterface::class => $configData,
            ConfigFileService::class => $config,
        ];
        $actor = [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminApp' => false, 'isAdminAcc' => false]),
            'getCSRF' => null,
        ];
        $denied = self::createConfiguredStub(SessionContext::class, $actor + ['getUserProfile' => new ProfileData()]);
        $allowed = self::createConfiguredStub(SessionContext::class, $actor + [
            'getUserProfile' => (new ProfileData())->setMgmUsers(true),
        ]);
        $unlock = fn(int $id, SessionContext $context): array => $this->dispatch(
            'get',
            'track/unlock/' . $id,
            ['isAjax' => '1'],
            [],
            $overrides + [Context::class => $context, SessionContext::class => $context],
            ['HTTP_ACCEPT' => 'application/json']
        );

        foreach ([
            [1, $denied, "You don't have permission to do this operation"],
            [$missingId, $allowed, 'Track not found'],
        ] as [$id, $context, $description]) {
            $result = $unlock($id, $context);
            self::assertSame(200, $result['code']);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($result['body'])
            );
            self::assertSame($before, $readTracks());
            self::assertSame($eventsBefore, $readEvents());
        }

        $result = $unlock(1, $allowed);
        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Track unlocked', 'data' => null],
            $this->decodeJson($result['body'])
        );
        $after = $readTracks();
        self::assertGreaterThan(0, (int)($after[1]['timeUnlock'] ?? 0));
        $before[1]['timeUnlock'] = $after[1]['timeUnlock'];
        self::assertSame($before, $after);

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        $event = array_pop($eventsAfter);
        self::assertSame($eventsBefore, $eventsAfter);
        self::assertSame('unlock.track', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
    }

    #[Test]
    public function trackUnlockUpdatesDbAndCheckTrackingCountsAllRows(): void
    {
        $pdo = getDbHandler()->getConnection();

        $unlockResult = $this->dispatch('post', 'track/unlock/1');
        $this->assertJsonOk($unlockResult, 'Track unlocked');
        self::assertSame(
            1,
            (int)$pdo->query('SELECT COUNT(*) FROM Track WHERE id = 1 AND timeUnlock IS NOT NULL')->fetchColumn()
        );

        // Seed 12 recent Track rows matching source='login' and client IP 192.0.2.10
        $repo = new TrackRepository(
            $this->db,
            $this->dbContext,
            self::createStub(EventDispatcherInterface::class),
            new QueryFactory('mysql')
        );
        $requestStub = $this->createStub(RequestService::class);
        $requestStub->method('getClientAddress')->willReturn('192.0.2.10');

        $trackService = new TrackService(
            $this->createStub(\SP\Domain\Config\Ports\ConfigFileService::class),
            self::createStub(EventDispatcherInterface::class),
            $this->dbContext,
            $repo,
            $requestStub
        );

        $now = time();
        for ($i = 0; $i < 12; $i++) {
            $trackService->add(new TrackRequest($now, 'login', '192.0.2.10'));
        }

        $trackRequest = $trackService->buildTrackRequest('login');
        $trackModel = new \SP\Domain\Security\Models\Track([
            'ipv4' => $trackRequest->getIpv4(),
            'ipv6' => $trackRequest->getIpv6(),
            'source' => $trackRequest->getSource(),
            'time' => $trackRequest->getTime(),
        ]);
        self::assertSame(12, $repo->getTracksForClientFromTime($trackModel)->getNumRows());
        self::assertTrue($trackService->checkTracking($trackRequest));
    }

    #[Test]
    public function pluginEnableDisableSingleDeleteUpdateDbWhileResetAndBatchDeleteCharacterizeDbState(): void
    {
        $pdo = getDbHandler()->getConnection();

        // 1. Enable/Disable/Single-Delete now succeed cleanly with QueryFactory('mysql')
        $enable1 = $this->dispatch('post', 'plugin/enable/1');
        $this->assertJsonOk($enable1, 'Plugin enabled');
        self::assertSame(1, (int)$this->fetchValue('SELECT enabled FROM Plugin WHERE id = 1'));

        $disable3 = $this->dispatch('post', 'plugin/disable/3');
        $this->assertJsonOk($disable3, 'Plugin disabled');
        self::assertSame(0, (int)$this->fetchValue('SELECT enabled FROM Plugin WHERE id = 3'));

        $delete1 = $this->dispatch('post', 'plugin/delete/1');
        $this->assertJsonOk($delete1, 'Plugin deleted');
        self::assertFalse($pdo->query('SELECT id FROM Plugin WHERE id = 1')->fetchColumn());

        // 2. Reset plugin 2 ('XML Exporter', Plugin.data='data', PluginData row exists) -> deletes PluginData, keeps Plugin.data!
        self::assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM PluginData WHERE name = 'XML Exporter'")->fetchColumn());
        $reset2 = $this->dispatch('post', 'plugin/reset/2');
        $this->assertJsonOk($reset2, 'Plugin reset');
        self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM PluginData WHERE name = 'XML Exporter'")->fetchColumn());
        self::assertSame('data', $this->fetchValue('SELECT data FROM Plugin WHERE id = 2'));

        // Second reset finds 0 rows in PluginData -> NoSuchItemException error
        $reset2Again = $this->dispatch('post', 'plugin/reset/2');
        self::assertSame(200, $reset2Again['code']);
        $resetAgainJson = $this->decodeJson($reset2Again['body']);
        self::assertSame('ERROR', $resetAgainJson['status']);

        // 3. Batch delete items=[3, 9999] -> deletes plugin 3 permanently without rollback before throwing affected !== count(ids)
        $batchDelete = $this->dispatch('post', 'plugin/delete', [], ['items' => ['3', '9999']]);
        self::assertSame(200, $batchDelete['code']);
        $batchJson = $this->decodeJson($batchDelete['body']);
        self::assertSame('ERROR', $batchJson['status']);
        self::assertSame('Error while deleting the plugins', $batchJson['description']);
        self::assertFalse($pdo->query('SELECT id FROM Plugin WHERE id = 3')->fetchColumn());
    }

    #[Test]
    public function trackClearPreservesRejectedWritesAndPersistsClearAudit(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readTracks = static fn(): array => $pdo->query('SELECT * FROM Track ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query('SELECT * FROM EventLog ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $tracksBefore = $readTracks();
        $eventsBefore = $readEvents();
        self::assertNotEmpty($tracksBefore);
        self::assertNotEmpty($eventsBefore);

        $configData = self::createConfiguredStub(ConfigDataInterface::class, array_replace(
            $this->getConfigData(),
            ['isLogEnabled' => true, 'getLogEvents' => ['clear.track']]
        ));
        $config = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $configData]);
        $token = 'v2.synthetic-track-clear-token';
        $actor = [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminApp' => false, 'isAdminAcc' => false]),
            'getCSRF' => $token,
        ];
        $clear = function (ProfileData $profile) use ($actor, $configData, $config, $token): array {
            $context = self::createConfiguredStub(SessionContext::class, $actor + ['getUserProfile' => $profile]);

            return $this->dispatch(
                'post',
                'track/clear',
                [],
                [],
                [
                    AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
                    Context::class => $context,
                    SessionContext::class => $context,
                    ConfigDataInterface::class => $configData,
                    ConfigFileService::class => $config,
                ],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $token]
            );
        };

        $this->assertJsonDenied($clear(new ProfileData()), "You don't have permission to do this operation");
        self::assertSame($tracksBefore, $readTracks());
        self::assertSame($eventsBefore, $readEvents());

        $this->assertJsonOk($clear((new ProfileData())->setMgmUsers(true)), 'Tracks cleared out');
        self::assertSame([], $readTracks());

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        $event = array_pop($eventsAfter);
        self::assertSame($eventsBefore, $eventsAfter);
        self::assertSame('clear.track', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
    }
}
