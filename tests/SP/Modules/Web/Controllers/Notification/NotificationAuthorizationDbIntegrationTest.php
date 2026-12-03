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

namespace SP\Tests\Modules\Web\Controllers\Notification;

use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\UserDataGenerator;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed characterization tests for Notification routes (UC-NOTIF-*),
 * cross-user / onlyAdmin / sticky isolation, polling (items/notifications),
 * form broadcast persistence, and non-atomic batch deletion against MariaDB.
 */
#[Group('integration')]
final class NotificationAuthorizationDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const MASTER_PASS = '12345678900';

    #[Test]
    public function anonymousAndIncompleteSessionsAreRejectedAcrossNotificationAndPollingRoutes(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $victim = $this->seedUser($pdo, 'notif_gate_victim', 5, new ProfileData());
        $seedId = $this->seedNotification(
            $pdo,
            'Alert',
            'Accounts',
            'Sensitive gate target description',
            $victim->id,
            0,
            0,
            0
        );

        $emptyProfile = new ProfileData();
        $incompleteUser = $this->seedUser($pdo, 'notif_gate_incomplete', 5, $emptyProfile);

        foreach ([
            'anonymous' => [false, false, null, null],
            'incomplete' => [true, false, $incompleteUser, $emptyProfile],
        ] as $label => [$loggedIn, $authCompleted, $actor, $actorProfile]) {
            foreach ([
                ['get', 'notification/index', [], []],
                ['get', 'notification/search', [], []],
                ['get', 'notification/create', [], []],
                ['get', 'notification/edit/' . $seedId, [], []],
                ['get', 'notification/view/' . $seedId, [], []],
                [
                    'post',
                    'notification/saveCreate',
                    [],
                    [
                        'notification_type' => 'Test',
                        'notification_component' => 'Accounts',
                        'notification_description' => 'Unauthorized',
                        'notification_user' => (string)$victim->id,
                    ],
                ],
                [
                    'post',
                    'notification/saveEdit/' . $seedId,
                    [],
                    [
                        'notification_type' => 'Test',
                        'notification_component' => 'Accounts',
                        'notification_description' => 'Edited Unauthorized',
                        'notification_user' => (string)$victim->id,
                    ],
                ],
                ['post', 'notification/check/' . $seedId, [], []],
                ['post', 'notification/delete/' . $seedId, [], []],
                ['post', 'notification/delete', [], ['items' => [$seedId]]],
            ] as [$method, $route, $get, $post]) {
                $res = $this->dispatchSessionState(
                    $method,
                    $route,
                    $loggedIn,
                    $authCompleted,
                    $actor,
                    $actorProfile,
                    $get,
                    $post
                );
                self::assertSame('', $res['body'], "$label $route");
            }

            // SimpleControllerBase::checks() redirects on HTML GET and emits JSON status 10 for JSON Accept
            $pollHtmlRes = $this->dispatchSessionState(
                'get',
                'items/notifications',
                $loggedIn,
                $authCompleted,
                $actor,
                $actorProfile
            );
            self::assertSame('', $pollHtmlRes['body'], "$label items/notifications html");

            $pollJsonRes = $this->dispatchSessionState(
                'get',
                'items/notifications',
                $loggedIn,
                $authCompleted,
                $actor,
                $actorProfile,
                [],
                [],
                [],
                ['HTTP_ACCEPT' => 'application/json']
            );
            $pollJson = $this->decodeJson($pollJsonRes['body']);
            self::assertSame(10, $pollJson['status'] ?? null, "$label items/notifications json");
            self::assertStringNotContainsString('Sensitive gate target description', $pollJsonRes['body']);
        }

        // Verify victim notification was neither marked read nor modified/deleted
        $row = $pdo->query('SELECT checked, description FROM Notification WHERE id = ' . $seedId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame(0, (int)$row['checked']);
        self::assertSame('Sensitive gate target description', $row['description']);
    }

    #[Test]
    public function nonAdminViewAndCheckBypassCrossUserAndOnlyAdminIsolationAndMutateSharedBroadcastState(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $emptyProfile = new ProfileData();
        $userA = $this->seedUser($pdo, 'notif_actor_a', 5, $emptyProfile);
        $userB = $this->seedUser($pdo, 'notif_victim_b', 6, $emptyProfile);

        $nPrivateB = $this->seedNotification(
            $pdo,
            'PrivateB',
            'Accounts',
            'SECRET_USER_B_NOTICE_TEXT',
            $userB->id,
            0,
            0,
            0
        );
        $nOnlyAdmin = $this->seedNotification(
            $pdo,
            'AdminOnly',
            'System',
            'SECRET_ONLY_ADMIN_NOTICE_TEXT',
            null,
            0,
            1,
            0
        );
        $nStickyBroadcast = $this->seedNotification(
            $pdo,
            'Broadcast',
            'General',
            'GLOBAL_STICKY_BROADCAST_TEXT',
            null,
            1,
            0,
            0
        );

        // 1. User A (blank ProfileData, non-admin) views User B's private notification and onlyAdmin=1 notification
        $viewB = $this->dispatchAsUser('get', 'notification/view/' . $nPrivateB, $userA, $emptyProfile);
        $viewBJson = $this->assertJsonOk($viewB);
        self::assertStringContainsString('SECRET_USER_B_NOTICE_TEXT', (string)($viewBJson['data']['html'] ?? ''));

        $viewAdmin = $this->dispatchAsUser('get', 'notification/view/' . $nOnlyAdmin, $userA, $emptyProfile);
        $viewAdminJson = $this->assertJsonOk($viewAdmin);
        self::assertStringContainsString('SECRET_ONLY_ADMIN_NOTICE_TEXT', (string)($viewAdminJson['data']['html'] ?? ''));

        // Missing ID returns HTTP 500 NoSuchItemException
        $viewMissing = $this->dispatchAsUser('get', 'notification/view/999999', $userA, $emptyProfile);
        self::assertSame(500, $viewMissing['code']);
        $viewMissingJson = $this->decodeJson($viewMissing['body']);
        self::assertSame('ERROR', $viewMissingJson['status'] ?? null);
        self::assertSame('Notification not found', $viewMissingJson['description'] ?? null);

        // 2. Under production DI (QueryFactory::mysql), non-admin User A marks User B's private notification
        //    AND onlyAdmin=1 notification checked=1 without cross-user or onlyAdmin isolation
        $checkB = $this->dispatchAsUser('post', 'notification/check/' . $nPrivateB, $userA, $emptyProfile);
        $this->assertJsonOk($checkB, 'Notification read');
        self::assertSame(1, (int)$pdo->query('SELECT checked FROM Notification WHERE id = ' . $nPrivateB)->fetchColumn());

        $checkAdmin = $this->dispatchAsUser('post', 'notification/check/' . $nOnlyAdmin, $userA, $emptyProfile);
        $this->assertJsonOk($checkAdmin, 'Notification read');
        self::assertSame(1, (int)$pdo->query('SELECT checked FROM Notification WHERE id = ' . $nOnlyAdmin)->fetchColumn());

        // 3. Shared broadcast read state: User B sees sticky broadcast before User A checks it; after User A checks it,
        //    checked=1 mutates the shared row so User B polling items/notifications returns count=0
        $pollBBefore = $this->dispatchAsUser('get', 'items/notifications', $userB, $emptyProfile);
        $pollBBeforeJson = $this->assertJsonOk($pollBBefore);
        self::assertSame(1, $pollBBeforeJson['data']['count'] ?? null);

        $checkSticky = $this->dispatchAsUser('post', 'notification/check/' . $nStickyBroadcast, $userA, $emptyProfile);
        $this->assertJsonOk($checkSticky, 'Notification read');
        self::assertSame(
            1,
            (int)$pdo->query('SELECT checked FROM Notification WHERE id = ' . $nStickyBroadcast)->fetchColumn()
        );

        $pollBAfter = $this->dispatchAsUser('get', 'items/notifications', $userB, $emptyProfile);
        $pollBAfterJson = $this->assertJsonOk($pollBAfter);
        self::assertSame(0, $pollBAfterJson['data']['count'] ?? null);

        // 4. Repeated check on already checked=1 row returns OK "Notification read" (PDO FOUND_ROWS matches 1 row)
        $recheck = $this->dispatchAsUser('post', 'notification/check/' . $nStickyBroadcast, $userA, $emptyProfile);
        $this->assertJsonOk($recheck, 'Notification read');
        self::assertSame(
            1,
            (int)$pdo->query('SELECT checked FROM Notification WHERE id = ' . $nStickyBroadcast)->fetchColumn()
        );
    }

    #[Test]
    public function deleteGetRecordsAuditAndDistinguishesStickyAndMixedRejections(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = new ProfileData();
        $owner = $this->seedUser($pdo, 'notif_get_owner', 5, $profile);
        $admin = $this->seedUser($pdo, 'notif_get_admin', 1, $profile, true);
        $rowId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic row', $owner->id, 0, 0, 0);
        $firstBatchId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic batch A', $owner->id, 0, 0, 0);
        $secondBatchId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic batch B', $owner->id, 0, 0, 0);
        $mixedId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic mixed target', $owner->id, 0, 0, 0);
        $stickyId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic sticky', $owner->id, 1, 0, 0);

        $config = [
            'isLogEnabled' => true,
            'getLogEvents' => ['delete.notification', 'delete.notification.selection'],
        ];
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $dispatch = fn(string $route, array $query, UserDto $actor) => $this->dispatchAsUser(
            'get',
            $route,
            $actor,
            $profile,
            $query,
            configOverrides: $config,
            server: $server,
            useMysqlQueryFactory: true
        );
        $readRows = static fn() => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn() => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN ('delete.notification', 'delete.notification.selection') ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();
        $auditBefore = $readAudit();
        $routes = [
            ['notification/delete/' . $rowId, []],
            ['notification/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ];

        foreach ($routes as [$route, $query]) {
            foreach ([false, true] as $loggedIn) {
                $result = $this->dispatchSessionState(
                    'get',
                    $route,
                    $loggedIn,
                    false,
                    $loggedIn ? $owner : null,
                    $loggedIn ? $profile : null,
                    $query,
                    configOverrides: $config,
                    server: $server,
                    useMysqlQueryFactory: true
                );
                $this->assertDeletionResponse($result, 10, 'Session not started or timed out');
                self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Session rejection must preserve notifications and deletion events');
            }
        }

        $missingId = 900001;
        foreach ([
            ['notification/delete/' . $missingId, [], 'Notification not found'],
            ['notification/delete/' . $stickyId, [], 'Notification not found'],
            ['notification/delete', ['items' => [$stickyId]], 'Error while deleting the notifications'],
            ['notification/delete', ['items' => [$missingId, 900002]], 'Error while deleting the notifications'],
        ] as [$route, $query, $description]) {
            $result = $dispatch($route, $query, $owner);
            $this->assertDeletionResponse($result, 'ERROR', $description);
            self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Rejected targets must preserve notifications and deletion events');
        }

        $mixed = $dispatch('notification/delete', ['items' => [$mixedId, $stickyId]], $owner);
        $this->assertDeletionResponse($mixed, 'ERROR', 'Error while deleting the notifications');
        $before = array_values(array_filter($before, static fn(array $row): bool => (int)$row['id'] !== $mixedId));
        self::assertTrue($before === $readRows(), 'Mixed selection must characterize exactly which notification was removed before the error');
        self::assertTrue($auditBefore === $readAudit(), 'Mixed selection error currently emits no deletion event');

        foreach ([
            [$routes[0], [$rowId], $owner, 'delete.notification', 'Notification deleted', 'Notification deleted' . PHP_EOL . 'Notification: ' . $rowId],
            [$routes[1], [$firstBatchId, $secondBatchId], $owner, 'delete.notification.selection', 'Notifications deleted', 'Notifications deleted'],
            [['notification/delete/' . $stickyId, []], [$stickyId], $admin, 'delete.notification', 'Notification deleted', 'Notification deleted' . PHP_EOL . 'Notification: ' . $stickyId],
        ] as [[$route, $query], $deletedIds, $actor, $action, $message, $description]) {
            $result = $dispatch($route, $query, $actor);
            $this->assertDeletionResponse($result, 'OK', $message);
            $before = array_values(array_filter($before, static fn(array $row): bool => !in_array((int)$row['id'], $deletedIds, true)));
            self::assertTrue($before === $readRows(), 'Successful deletion must remove only the requested notifications');
            $events = $readAudit();
            self::assertCount(count($auditBefore) + 1, $events);
            self::assertTrue($auditBefore === array_slice($events, 0, count($auditBefore)), 'Existing audit events must be preserved');
            $event = $events[count($auditBefore)];
            self::assertTrue(
                $event['action'] === $action && (int)$event['userId'] === $actor->id && $event['login'] === $actor->login
                    && $event['level'] === 'INFO' && $event['description'] === $description,
                'Deletion audit must identify the actor and record the expected row or selection event'
            );
            $auditBefore = $events;
        }
    }

    private function assertDeletionResponse(array $result, string|int $status, string $description): void
    {
        self::assertSame(200, $result['code']);
        $expected = $status === 10
            ? ['status' => 10, 'description' => $description, 'data' => [], 'messages' => []]
            : ['status' => $status, 'description' => $description, 'data' => null];
        self::assertTrue(json_decode($result['body'], true) === $expected, 'GET deletion must return the expected response envelope');
    }

    #[Test]
    public function deleteLacksAclCheckAllowsCrossUserAndOnlyAdminDeletionAndIsNonTransactionalOnBatch(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $emptyProfile = new ProfileData();
        $userA = $this->seedUser($pdo, 'notif_del_a', 5, $emptyProfile);
        $userB = $this->seedUser($pdo, 'notif_del_b', 6, $emptyProfile);
        $admin = $this->seedUser($pdo, 'notif_del_admin', 1, $emptyProfile, true);

        $nB1 = $this->seedNotification($pdo, 'PrivB1', 'Accounts', 'User B row 1', $userB->id, 0, 0, 0);
        $nB2 = $this->seedNotification($pdo, 'PrivB2', 'Accounts', 'User B row 2', $userB->id, 0, 0, 0);
        $nB3 = $this->seedNotification($pdo, 'PrivB3', 'Accounts', 'User B row 3', $userB->id, 0, 0, 0);
        $nOnlyAdmin = $this->seedNotification($pdo, 'AdminDel', 'System', 'Admin only row', null, 0, 1, 0);
        $nSticky = $this->seedNotification($pdo, 'Sticky', 'System', 'Sticky row', null, 1, 0, 0);
        $nAdminVictim1 = $this->seedNotification($pdo, 'AdmV1', 'System', 'Admin batch victim 1', $userB->id, 0, 0, 0);
        $nAdminVictim2 = $this->seedNotification($pdo, 'AdmV2', 'System', 'Admin batch victim 2', $userB->id, 0, 0, 0);

        // 1. Under production DI (QueryFactory::mysql), single delete($id) lacks NOTIFICATION_DELETE ACL check:
        //    non-admin User A deletes User B's notification
        $delB1 = $this->dispatchAsUser('post', 'notification/delete/' . $nB1, $userA, $emptyProfile);
        $this->assertJsonOk($delB1, 'Notification deleted');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nB1)->fetchColumn());

        // 2. Batch delete also lacks NOTIFICATION_DELETE ACL check: User A deletes User B's row and onlyAdmin=1 row
        $batchDelCommon = $this->dispatchAsUser(
            'post',
            'notification/delete',
            $userA,
            $emptyProfile,
            [],
            ['items' => [$nB2, $nOnlyAdmin]]
        );
        $this->assertJsonOk($batchDelCommon, 'Notifications deleted');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nB2)->fetchColumn());
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nOnlyAdmin)->fetchColumn());

        // 3. Non-admin cannot delete sticky=1 row (WHERE id = :id AND sticky = 0)
        $delSticky = $this->dispatchAsUser('post', 'notification/delete/' . $nSticky, $userA, $emptyProfile);
        $delStickyJson = $this->decodeJson($delSticky['body']);
        self::assertSame('ERROR', $delStickyJson['status'] ?? null);
        self::assertSame('Notification not found', $delStickyJson['description'] ?? null);
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nSticky)->fetchColumn());

        // 4. Empty batch items=[] returns OK without DB changes (tested under default QueryFactory::COMMON)
        $emptyBatch = $this->dispatchAsUser(
            'post',
            'notification/delete',
            $userA,
            $emptyProfile,
            [],
            ['items' => []]
        );
        $this->assertJsonOk($emptyBatch, 'Notifications deleted');
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nB3)->fetchColumn());

        // 5. Non-admin mixed batch [otherUserNonSticky, sticky] permanently deletes otherUserNonSticky without a transaction
        $nonAdminMixed = $this->dispatchAsUser(
            'post',
            'notification/delete',
            $userA,
            $emptyProfile,
            [],
            ['items' => [$nB3, $nSticky]]
        );
        $nonAdminMixedJson = $this->decodeJson($nonAdminMixed['body']);
        self::assertSame('ERROR', $nonAdminMixedJson['status'] ?? null);
        self::assertSame('Error while deleting the notifications', $nonAdminMixedJson['description'] ?? null);
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nB3)->fetchColumn());
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nSticky)->fetchColumn());

        // 6. Admin mixed [valid, 999999] and duplicate [valid, valid] also delete valid rows outside any transaction
        $adminMixed = $this->dispatchAsUser(
            'post',
            'notification/delete',
            $admin,
            $emptyProfile,
            [],
            ['items' => [$nAdminVictim1, 999999]]
        );
        $adminMixedJson = $this->decodeJson($adminMixed['body']);
        self::assertSame('ERROR', $adminMixedJson['status'] ?? null);
        self::assertSame('Error while deleting the notifications', $adminMixedJson['description'] ?? null);
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nAdminVictim1)->fetchColumn());

        $adminDup = $this->dispatchAsUser(
            'post',
            'notification/delete',
            $admin,
            $emptyProfile,
            [],
            ['items' => [$nAdminVictim2, $nAdminVictim2]]
        );
        $adminDupJson = $this->decodeJson($adminDup['body']);
        self::assertSame('ERROR', $adminDupJson['status'] ?? null);
        self::assertSame('Error while deleting the notifications', $adminDupJson['description'] ?? null);
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nAdminVictim2)->fetchColumn());

        // Admin single delete sticky=1 succeeds with QueryFactory('mysql')
        $adminDelSticky = $this->dispatchAsUser('post', 'notification/delete/' . $nSticky, $admin, $emptyProfile, [], [], [], [], true);
        $this->assertJsonOk($adminDelSticky, 'Notification deleted');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE id = ' . $nSticky)->fetchColumn());
    }

    #[Test]
    public function searchAndPollingExposeAsymmetricVisibilityAcrossAdminOnlyNullUserAndStickyNotifications(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $emptyProfile = new ProfileData();
        $userA = $this->seedUser($pdo, 'notif_vis_a', 5, $emptyProfile);
        $userB = $this->seedUser($pdo, 'notif_vis_b', 6, $emptyProfile);
        $admin = $this->seedUser($pdo, 'notif_vis_admin', 1, $emptyProfile, true);

        $this->seedNotification($pdo, 'OwnA', 'Accounts', 'DESC_OWN_A', $userA->id, 0, 0, 0);
        $this->seedNotification($pdo, 'OwnB', 'Accounts', 'DESC_OWN_B', $userB->id, 0, 0, 0);
        $this->seedNotification($pdo, 'AdmSticky', 'System', 'DESC_ADMIN_STICKY', null, 1, 1, 0);
        $this->seedNotification($pdo, 'AdmUserB', 'System', 'DESC_ADMIN_USER_B', $userB->id, 0, 1, 0);
        $this->seedNotification($pdo, 'NullNonSticky', 'System', 'DESC_NULL_NONSTICKY', null, 0, 0, 0);
        $this->seedNotification($pdo, 'GlobalSticky', 'General', 'DESC_GLOBAL_STICKY', null, 1, 0, 0);

        // 1. Non-admin search (searchForUserId): leaks onlyAdmin=1 sticky=1 due to bare "OR sticky = 1",
        //    includes (userId IS NULL AND onlyAdmin = 0), excludes OwnB & AdmUserB
        $userSearch = $this->dispatchAsUser('get', 'notification/search', $userA, $emptyProfile);
        $userSearchJson = $this->assertJsonOk($userSearch);
        $userHtml = (string)($userSearchJson['data']['html'] ?? '');
        self::assertStringContainsString('DESC_OWN_A', $userHtml);
        self::assertStringContainsString('DESC_ADMIN_STICKY', $userHtml);
        self::assertStringContainsString('DESC_NULL_NONSTICKY', $userHtml);
        self::assertStringContainsString('DESC_GLOBAL_STICKY', $userHtml);
        self::assertStringNotContainsString('DESC_OWN_B', $userHtml);
        self::assertStringNotContainsString('DESC_ADMIN_USER_B', $userHtml);

        // 2. Non-admin polling (getAllActiveForUserId): returns OwnA and GlobalSticky,
        //    excludes AdmSticky (onlyAdmin=0) and NullNonSticky (userId IS NULL omitted!)
        $userPoll = $this->dispatchAsUser('get', 'items/notifications', $userA, $emptyProfile);
        $userPollJson = $this->assertJsonOk($userPoll);
        self::assertSame(2, $userPollJson['data']['count'] ?? null);
        $userPollItems = implode(' | ', $userPollJson['data']['notifications'] ?? []);
        self::assertStringContainsString('DESC_OWN_A', $userPollItems);
        self::assertStringContainsString('DESC_GLOBAL_STICKY', $userPollItems);
        self::assertStringNotContainsString('DESC_ADMIN_STICKY', $userPollItems);
        self::assertStringNotContainsString('DESC_NULL_NONSTICKY', $userPollItems);

        // 3. Admin search (searchForAdmin): omits NullNonSticky (userId IS NULL, onlyAdmin=0, sticky=0), includes AdmUserB
        $adminSearch = $this->dispatchAsUser('get', 'notification/search', $admin, $emptyProfile);
        $adminSearchJson = $this->assertJsonOk($adminSearch);
        $adminHtml = (string)($adminSearchJson['data']['html'] ?? '');
        self::assertStringContainsString('DESC_ADMIN_STICKY', $adminHtml);
        self::assertStringContainsString('DESC_ADMIN_USER_B', $adminHtml);
        self::assertStringContainsString('DESC_GLOBAL_STICKY', $adminHtml);
        self::assertStringNotContainsString('DESC_NULL_NONSTICKY', $adminHtml);
        self::assertStringNotContainsString('DESC_OWN_A', $adminHtml);

        // 4. Admin polling (getAllActiveForAdmin): includes NullNonSticky (userId IS NULL),
        //    omits AdmUserB (userId = B->id, onlyAdmin = 1, sticky = 0)!
        $adminPoll = $this->dispatchAsUser('get', 'items/notifications', $admin, $emptyProfile);
        $adminPollJson = $this->assertJsonOk($adminPoll);
        self::assertSame(3, $adminPollJson['data']['count'] ?? null);
        $adminPollItems = implode(' | ', $adminPollJson['data']['notifications'] ?? []);
        self::assertStringContainsString('DESC_ADMIN_STICKY', $adminPollItems);
        self::assertStringContainsString('DESC_NULL_NONSTICKY', $adminPollItems);
        self::assertStringContainsString('DESC_GLOBAL_STICKY', $adminPollItems);
        self::assertStringNotContainsString('DESC_ADMIN_USER_B', $adminPollItems);
    }

    #[Test]
    public function createAndEditDenyNonAdminBlockBroadcastFormSubmissionsAndResetCheckedState(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $emptyProfile = new ProfileData();
        $nonAdmin = $this->seedUser($pdo, 'notif_mgmt_nonadmin', 5, $emptyProfile);
        $admin = $this->seedUser($pdo, 'notif_mgmt_admin', 1, $emptyProfile, true);

        $existingCheckedId = $this->seedNotification(
            $pdo,
            'Existing',
            'Accounts',
            'Already checked content',
            $nonAdmin->id,
            0,
            0,
            1
        );

        // 1. Non-admin is denied create, edit, saveCreate, saveEdit
        foreach ([
            ['get', 'notification/create', []],
            ['get', 'notification/edit/' . $existingCheckedId, []],
            [
                'post',
                'notification/saveCreate',
                [
                    'notification_type' => 'Notice',
                    'notification_component' => 'Accounts',
                    'notification_description' => 'Non-admin create attempt',
                    'notification_user' => (string)$nonAdmin->id,
                ],
            ],
            [
                'post',
                'notification/saveEdit/' . $existingCheckedId,
                [
                    'notification_type' => 'Notice',
                    'notification_component' => 'Accounts',
                    'notification_description' => 'Non-admin edit attempt',
                    'notification_user' => (string)$nonAdmin->id,
                ],
            ],
        ] as [$method, $route, $post]) {
            $res = $this->dispatchAsUser($method, $route, $nonAdmin, $emptyProfile, [], $post);
            $this->assertJsonDenied($res, "You don't have permission to do this operation");
        }

        // 2. Broadcast via HTML <select> empty option ('') OR omitted notification_user:
        //    Filter::getInt('') returns null (not 0), so $userId === 0 is false, sticky/onlyAdmin stay false,
        //    and NotificationForm rejects both with ValidationException "A target  is needed"
        foreach ([
            'empty_select' => ['notification_user' => ''],
            'omitted_user' => [],
        ] as $label => $userParam) {
            $res = $this->dispatchAsUser(
                'post',
                'notification/saveCreate',
                $admin,
                $emptyProfile,
                [],
                array_merge(
                    [
                        'notification_type' => 'Notice',
                        'notification_component' => 'System',
                        'notification_description' => 'Broadcast ' . $label,
                        'notification_sticky' => 'on',
                    ],
                    $userParam
                )
            );
            $json = $this->decodeJson($res['body']);
            self::assertSame('ERROR', $json['status'] ?? null, $label);
            self::assertSame('A target  is needed', $json['description'] ?? null, $label);
        }

        // 3. Explicit notification_user='0' + sticky=1 passes NotificationForm validation and sets userId=0,
        //    then fails MariaDB FK fk_Notification_userId -> ERROR "Error while adding the notification"
        $fkBroadcastRes = $this->dispatchAsUser(
            'post',
            'notification/saveCreate',
            $admin,
            $emptyProfile,
            [],
            [
                'notification_type' => 'Notice',
                'notification_component' => 'System',
                'notification_description' => 'Broadcast explicit userId=0',
                'notification_user' => '0',
                'notification_sticky' => 'on',
            ]
        );
        $fkBroadcastJson = $this->decodeJson($fkBroadcastRes['body']);
        self::assertSame('ERROR', $fkBroadcastJson['status'] ?? null);
        self::assertSame('Integrity constraint', $fkBroadcastJson['description'] ?? null);

        // 4. Admin creating for explicit valid userId persists checked=0 notification in MariaDB (works under QueryFactory::COMMON)
        $createOkRes = $this->dispatchAsUser(
            'post',
            'notification/saveCreate',
            $admin,
            $emptyProfile,
            [],
            [
                'notification_type' => 'Notice',
                'notification_component' => 'System',
                'notification_description' => 'Created for explicit user',
                'notification_user' => (string)$nonAdmin->id,
            ]
        );
        $this->assertJsonOk($createOkRes, 'Notification created');
        self::assertSame(
            2,
            (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE userId = ' . $nonAdmin->id)->fetchColumn()
        );

        // 5. Under production DI (QueryFactory::mysql) and fixed NotificationRepository::update(), saveEdit succeeds,
        //    updates fields, and resets checked=1 back to checked=0 when notification_checkout is omitted
        $editRes = $this->dispatchAsUser(
            'post',
            'notification/saveEdit/' . $existingCheckedId,
            $admin,
            $emptyProfile,
            [],
            [
                'notification_type' => 'ExistingEdited',
                'notification_component' => 'Accounts',
                'notification_description' => 'Updated content resets checked state',
                'notification_user' => (string)$nonAdmin->id,
            ]
        );
        $this->assertJsonOk($editRes, 'Notification updated');

        $editedRow = $pdo->query(
            'SELECT type, checked, description FROM Notification WHERE id = ' . $existingCheckedId
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($editedRow);
        self::assertSame('ExistingEdited', $editedRow['type']);
        self::assertSame(0, (int)$editedRow['checked']);
        self::assertSame('Updated content resets checked state', $editedRow['description']);

        // 6. Editing non-existent ID returns OK "Notification updated" with 0 affected rows
        $editMissingRes = $this->dispatchAsUser(
            'post',
            'notification/saveEdit/999999',
            $admin,
            $emptyProfile,
            [],
            [
                'notification_type' => 'Ghost',
                'notification_component' => 'Accounts',
                'notification_description' => 'Missing notification',
                'notification_user' => (string)$nonAdmin->id,
            ]
        );
        $this->assertJsonOk($editMissingRes, 'Notification updated');
    }

    /**
     * @param array<string, mixed> $paramsGet
     * @param array<string, mixed> $paramsPost
     * @param array<string, mixed> $configOverrides
     * @param array<string, string> $server
     * @return array{body: string, code: int}
     */
    private function dispatchAsUser(
        string      $method,
        string      $route,
        UserDto     $user,
        ProfileData $profile,
        array       $paramsGet = [],
        array       $paramsPost = [],
        array       $configOverrides = [],
        array       $server = [],
        bool        $useMysqlQueryFactory = false
    ): array {
        return $this->dispatchSessionState(
            $method,
            $route,
            true,
            true,
            $user,
            $profile,
            $paramsGet,
            $paramsPost,
            $configOverrides,
            $server,
            $useMysqlQueryFactory
        );
    }

    /**
     * @param array<string, mixed> $paramsGet
     * @param array<string, mixed> $paramsPost
     * @param array<string, mixed> $configOverrides
     * @param array<string, string> $server
     * @return array{body: string, code: int}
     */
    private function dispatchSessionState(
        string       $method,
        string       $route,
        bool         $loggedIn,
        bool         $authCompleted,
        ?UserDto     $user,
        ?ProfileData $profile,
        array        $paramsGet = [],
        array        $paramsPost = [],
        array        $configOverrides = [],
        array        $server = [],
        bool         $useMysqlQueryFactory = false
    ): array {
        $context = $this->buildSessionContext($loggedIn, $authCompleted, $user, $profile);
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge($this->getConfigData(), $configOverrides)
        );
        $configFileService = $this->createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        $request = static::buildRequest(
            $method,
            'index.php',
            array_merge(['r' => $route], $paramsGet),
            $paramsPost,
            [],
            $server
        );

        $overrides = [
            Context::class => $context,
            ConfigFileService::class => $configFileService,
            ConfigDataInterface::class => $configData,
            AclInterface::class => autowire(Acl::class)
                ->constructorParameter('actions', get(ActionsInterface::class)),
        ];

        if ($useMysqlQueryFactory) {
            $overrides[\Aura\SqlQuery\QueryFactory::class] = $this->queryFactory;
        }

        $container = $this->buildContainer($request, $overrides);

        ob_start();
        try {
            static::runApp($container);
        } finally {
            $echoed = (string)ob_get_clean();
        }

        /** @var Response $response */
        $response = $container->get(Response::class);
        $body = (string)$response->body();

        return [
            'body' => $body !== '' ? $body : $echoed,
            'code' => (int)$response->code(),
        ];
    }

    private function buildSessionContext(
        bool         $loggedIn,
        bool         $authCompleted,
        ?UserDto     $user,
        ?ProfileData $profile
    ): SessionContext {
        $sidStartTime = time();
        $vault = self::createStub(VaultInterface::class);
        $vault->method('getData')->willReturn(self::MASTER_PASS);
        $vault->method('reKey')->willReturnSelf();
        $transient = ['_masterpass' => self::MASTER_PASS];

        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn($loggedIn);
        $context->method('getAuthCompleted')->willReturn($authCompleted);
        $context->method('getUserData')->willReturn($user ?? new UserDto());
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getCSRF')->willReturn(null);
        $context->method('getSearchFilters')->willReturn(null);
        $context->method('getSidStartTime')->willReturn($sidStartTime);
        $context->method('getVault')->willReturn($vault);
        $context->method('getTrasientKey')->willReturnCallback(
            static fn(string $key, mixed $default = null) => $transient[$key] ?? $default
        );
        $context->method('setTrasientKey')->willReturnCallback(
            static function (string $key, mixed $value) use (&$transient) {
                $transient[$key] = $value;

                return $value;
            }
        );

        return $context;
    }

    private function seedUser(
        PDO         $pdo,
        string      $login,
        int         $userGroupId,
        ProfileData $profile,
        bool        $isAdminApp = false
    ): UserDto {
        $profileStmt = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (?, ?)');
        $profileStmt->execute(['Profile ' . $login, Serde::serialize($profile)]);
        $profileId = (int)$pdo->lastInsertId();

        $userStmt = $pdo->prepare(
            'INSERT INTO User (name, userGroupId, login, pass, email, userProfileId, isAdminApp, isAdminAcc, isDisabled, hashSalt, isChangePass, isChangedPass, isLdap, isMigrate, lastUpdateMPass, preferences)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, 0, 0, 0, 1528236611, ?)'
        );
        $userStmt->execute([
            'Synthetic ' . $login,
            $userGroupId,
            $login,
            Hash::hashKey('synthetic-pass-' . $login),
            $login . '@example.test',
            $profileId,
            $isAdminApp ? 1 : 0,
            sha1($login),
            Serde::serialize(new UserPreferences(['lang' => 'en_US'])),
        ]);
        $userId = (int)$pdo->lastInsertId();

        return UserDto::fromModel(UserDataGenerator::factory()->buildUserData())->mutate([
            'id' => $userId,
            'userGroupId' => $userGroupId,
            'userProfileId' => $profileId,
            'login' => $login,
            'ssoLogin' => $login,
            'name' => 'Synthetic ' . $login,
            'email' => $login . '@example.test',
            'lastUpdateMPass' => 1528236611,
            'isAdminApp' => $isAdminApp,
            'isAdminAcc' => false,
            'isDisabled' => false,
            'isChangePass' => false,
            'isChangedPass' => false,
            'isLdap' => false,
            'isMigrate' => false,
            'preferences' => new UserPreferences(['lang' => 'en_US']),
        ]);
    }

    private function seedNotification(
        PDO     $pdo,
        string  $type,
        string  $component,
        string  $description,
        ?int    $userId,
        int     $sticky,
        int     $onlyAdmin,
        int     $checked
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO Notification (type, component, description, date, checked, userId, sticky, onlyAdmin)
             VALUES (?, ?, ?, UNIX_TIMESTAMP(), ?, ?, ?, ?)'
        );
        $stmt->execute([
            $type,
            $component,
            $description,
            $checked,
            $userId,
            $sticky,
            $onlyAdmin,
        ]);

        return (int)$pdo->lastInsertId();
    }
}
