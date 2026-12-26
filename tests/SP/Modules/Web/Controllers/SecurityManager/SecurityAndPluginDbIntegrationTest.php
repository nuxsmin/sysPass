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
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Services\Track as TrackService;
use SP\Infrastructure\Security\Repositories\Track as TrackRepository;
use SP\Tests\DatabaseIntegrationTestCase;

use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP & service characterization tests for Eventlog, Track, and Plugin controllers:
 * - Event Log Clear authorization and offline reset receipt retention
 * - Track\UnlockController, Plugin\EnableController, Plugin\DisableController, and single Plugin\DeleteController
 *   crashing HTTP 500 JSON via `Common\Update::limit(1)` / `Common\Delete::limit(1)` `Error`
 * - TrackRepository::getTracksForClientFromTime() `->limit(1)` capping attempt count at 1 and disabling lockout delay
 * - Plugin\ResetController deleting `PluginData` while leaving `Plugin.data` untouched, and non-transactional `plugin/delete` batch
 */
#[Group('integration')]
final class SecurityAndPluginDbIntegrationTest extends DatabaseIntegrationTestCase
{
    #[Test]
    public function deniedEventlogClearPreservesEveryRow(): void
    {
        $pdo = getDbHandler()->getConnection();
        $this->insertOfflineResetReceipt($pdo);
        $query = 'SELECT * FROM EventLog ORDER BY id';
        $before = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(15, $before);

        $acl = $this->createMock(AclInterface::class);
        $acl->expects(self::once())->method('checkUserAccess')
            ->with(AclActionsInterface::EVENTLOG_CLEAR)
            ->willReturn(false);

        $result = $this->dispatch('post', 'eventlog/clear', [], [], [AclInterface::class => $acl]);

        $this->assertJsonDenied($result, 'You don\'t have permission to do this operation');
        self::assertTrue($before === $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC), 'Event Log changed on denial');
    }

    #[Test]
    public function authorizedEventlogClearRetainsOnlyTheValidOfflineResetReceipt(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::assertSame(14, (int)$pdo->query('SELECT COUNT(*) FROM EventLog')->fetchColumn());
        $this->insertOfflineResetReceipt($pdo);
        $receipt = $pdo->query('SELECT * FROM EventLog WHERE id = LAST_INSERT_ID()')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($receipt);

        $result = $this->dispatch('post', 'eventlog/clear');

        $this->assertJsonOk($result, 'Event log cleared. Valid offline TOTP reset receipts are kept.');
        self::assertSame([$receipt], $pdo->query('SELECT * FROM EventLog')->fetchAll(PDO::FETCH_ASSOC));
    }

    private function insertOfflineResetReceipt(PDO $pdo): void
    {
        $insert = $pdo->prepare(
            "INSERT INTO EventLog (date, ipAddress, action, level, description) VALUES (0, '', 'totp.reset', 'INFO', ?)"
        );
        $insert->execute([json_encode([
            'targetUserId' => 1,
            'operationId' => str_repeat('a', 32),
            'caseRevision' => str_repeat('b', 32),
            'authorization' => 'master_password',
            'reason' => 'offline_last_administrator_recovery',
            'result' => 'reset_pending',
        ], JSON_THROW_ON_ERROR)]);
    }

    #[Test]
    public function trackMutationsRejectGetWithoutChangingRows(): void
    {
        $pdo = getDbHandler()->getConnection();
        $query = 'SELECT * FROM Track ORDER BY id';
        $before = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
        self::assertNotEmpty($before);

        foreach (['track/unlock/1', 'track/clear'] as $route) {
            $this->assertJsonDenied($this->dispatch('get', $route), "You don't have permission to do this operation");
            self::assertSame($before, $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC));
        }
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
}
