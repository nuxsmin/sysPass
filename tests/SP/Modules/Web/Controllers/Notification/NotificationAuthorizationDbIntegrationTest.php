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

use DOMDocument;
use DOMXPath;
use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Core\Crypt\Csrf;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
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

        $emptyProfile = new ProfileData();
        $victim = $this->seedUser($pdo, 'notif_gate_victim', 5, $emptyProfile);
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

        $incompleteUser = $this->seedUser($pdo, 'notif_gate_incomplete', 5, $emptyProfile);
        $token = 'v2.' . bin2hex(random_bytes(32));
        $ajaxHeaders = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $indexHeaders = ['HTTP_ACCEPT' => 'text/html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $createParams = [
            'notification_type' => 'Test',
            'notification_component' => 'Accounts',
            'notification_description' => 'Unauthorized',
            'notification_user' => (string)$victim->id,
        ];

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
                ['post', 'notification/saveCreate', [], $createParams],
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

            foreach ([
                ['get', 'notification/index', []],
                ['get', 'notification/create', []],
                ['get', 'notification/edit/' . $seedId, []],
                ['get', 'notification/search', []],
                ['get', 'items/notifications', []],
                ['post', 'notification/saveCreate', $createParams],
                ['post', 'notification/saveEdit/' . $seedId, $createParams],
            ] as [$method, $route, $post]) {
                $jsonResponse = $this->dispatchSessionState(
                    $method,
                    $route,
                    $loggedIn,
                    $authCompleted,
                    $actor,
                    $actorProfile,
                    paramsPost: $post,
                    server: $ajaxHeaders + ['HTTP_X_CSRF' => $token],
                    sessionCsrf: $token
                );
                self::assertSame(200, $jsonResponse['code'], "$label $route");
                self::assertSame('application/json; charset=utf-8', $jsonResponse['contentType'], "$label $route");
                self::assertSame(
                    ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []],
                    $this->decodeJson($jsonResponse['body']),
                    "$label $route"
                );
            }

            $indexResponse = $this->dispatchSessionState(
                'get',
                'notification/index',
                $loggedIn,
                $authCompleted,
                $actor,
                $actorProfile,
                server: $indexHeaders + ['HTTP_X_CSRF' => $token],
                sessionCsrf: $token
            );
            self::assertSame(200, $indexResponse['code'], $label);
            self::assertSame('text/html; charset=utf-8', $indexResponse['contentType'], $label);
            self::assertSame('<script>sysPassApp.actions.main.logout();</script>', $indexResponse['body'], $label);

            // SimpleControllerBase::checks() redirects on HTML GET and emits JSON status 10 for JSON Accept
            $pollHtmlRes = $this->dispatchSessionState(
                'get',
                'items/notifications',
                $loggedIn,
                $authCompleted,
                $actor,
                $actorProfile
            );
            self::assertSame(302, $pollHtmlRes['code'], "$label items/notifications html");
            self::assertSame('', $pollHtmlRes['body'], "$label items/notifications html");
        }

        foreach ([
            'missing token' => [],
            'invalid token' => ['HTTP_X_CSRF' => 'v2.synthetic-invalid-token'],
        ] as $label => $tokenHeaders) {
            foreach (['notification/search', 'items/notifications'] as $route) {
                $denied = $this->dispatchAsUser(
                    'get',
                    $route,
                    $victim,
                    $emptyProfile,
                    server: $ajaxHeaders + $tokenHeaders,
                    sessionCsrf: $token
                );
                self::assertSame(500, $denied['code'], "$label $route");
                self::assertSame('application/json; charset=utf-8', $denied['contentType'], "$label $route");
                self::assertSame(
                    ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null],
                    $this->decodeJson($denied['body']),
                    "$label $route"
                );
            }

            $indexDenied = $this->dispatchAsUser(
                'get',
                'notification/index',
                $victim,
                $emptyProfile,
                server: $indexHeaders + $tokenHeaders,
                sessionCsrf: $token
            );
            self::assertSame(500, $indexDenied['code'], $label);
            self::assertSame('Invalid request token', $indexDenied['body'], $label);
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
    public function checkGetPreservesRowsOnRejectionAndPersistsAuditOnSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $profile = new ProfileData();
        $owner = $this->seedUser($pdo, 'notif_check_owner', 5, $profile);
        $targetId = $this->seedNotification($pdo, 'Notice', 'Accounts', 'Unread target', $owner->id, 0, 0, 0);
        $this->seedNotification($pdo, 'Notice', 'Accounts', 'Unrelated unread notification', $owner->id, 0, 0, 0);
        $route = 'notification/check/' . $targetId;
        $token = 'v2.' . bin2hex(random_bytes(32));
        $ajaxHeaders = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $validHeaders = $ajaxHeaders + ['HTTP_X_CSRF' => $token];
        $config = ['isLogEnabled' => true, 'getLogEvents' => ['check.notification']];
        $readRows = static fn(): array => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'check.notification' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();
        $auditBefore = $readAudit();

        $sessionError = [
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ];
        foreach ([
            'anonymous' => [false, null, null],
            'incomplete session' => [true, $owner, $profile],
        ] as $label => [$loggedIn, $actor, $actorProfile]) {
            $denied = $this->dispatchSessionState(
                'get',
                $route,
                $loggedIn,
                false,
                $actor,
                $actorProfile,
                configOverrides: $config,
                server: $validHeaders,
                sessionCsrf: $token
            );
            self::assertSame(200, $denied['code'], $label);
            self::assertSame('application/json; charset=utf-8', $denied['contentType'], $label);
            self::assertSame($sessionError, $this->decodeJson($denied['body']), $label);
            self::assertSame($before, $readRows(), $label);
            self::assertSame($auditBefore, $readAudit(), $label);
        }

        foreach ([
            'missing token' => [$route, $ajaxHeaders, 500, 'Invalid request token'],
            'invalid token' => [
                $route, $ajaxHeaders + ['HTTP_X_CSRF' => 'v2.synthetic-invalid-token'], 500, 'Invalid request token',
            ],
            'missing notification' => ['notification/check/999999', $validHeaders, 200, 'Notification not found'],
        ] as $label => [$requestRoute, $headers, $code, $description]) {
            $rejected = $this->dispatchAsUser(
                'get',
                $requestRoute,
                $owner,
                $profile,
                configOverrides: $config,
                server: $headers,
                sessionCsrf: $token
            );
            self::assertSame($code, $rejected['code'], $label);
            self::assertSame('application/json; charset=utf-8', $rejected['contentType'], $label);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($rejected['body']),
                $label
            );
            self::assertSame($before, $readRows(), $label);
            self::assertSame($auditBefore, $readAudit(), $label);
        }

        $checked = $this->dispatchAsUser(
            'get',
            $route,
            $owner,
            $profile,
            configOverrides: $config,
            server: $validHeaders,
            sessionCsrf: $token
        );
        self::assertSame(200, $checked['code']);
        self::assertSame('application/json; charset=utf-8', $checked['contentType']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Notification read', 'data' => null],
            $this->decodeJson($checked['body'])
        );

        $after = $readRows();
        self::assertCount(count($before), $after);
        self::assertSame($targetId, (int)$before[0]['id']);
        self::assertSame('0', (string)$before[0]['checked']);
        self::assertSame('1', (string)$after[0]['checked']);
        $expectedAfter = $before;
        $expectedAfter[0]['checked'] = $after[0]['checked'];
        self::assertSame($expectedAfter, $after);

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('check.notification', $event['action']);
        self::assertSame($owner->id, (int)$event['userId']);
        self::assertSame($owner->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame("Notification read\nNotification: $targetId", $event['description']);
    }

    #[Test]
    public function notificationIndexReturnsHtmlGridForCompletedSessions(): void
    {
        $pdo = getDbHandler()->getConnection();
        self::truncateTable('Notification');

        $profile = new ProfileData();
        $owner = $this->seedUser($pdo, 'notif_index_owner', 5, $profile);
        $admin = $this->seedUser($pdo, 'notif_index_admin', 1, $profile, true);
        $ownerId = $this->seedNotification($pdo, 'Info', 'Index', 'Owner notice', $owner->id, 0, 0, 0);
        $adminId = $this->seedNotification($pdo, 'Info', 'Index', 'Admin notice', $admin->id, 0, 0, 0);
        $sharedId = $this->seedNotification($pdo, 'Info', 'Index', 'Shared notice', null, 1, 0, 0);
        $token = 'v2.' . bin2hex(random_bytes(32));
        $headers = [
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_X_CSRF' => $token,
        ];

        foreach ([
            [$owner, [$ownerId => 'Owner notice', $sharedId => 'Shared notice']],
            [$admin, [$adminId => 'Admin notice', $sharedId => 'Shared notice']],
        ] as [$actor, $expected]) {
            $result = $this->dispatchAsUser(
                'get',
                'notification/index',
                $actor,
                $profile,
                server: $headers,
                sessionCsrf: $token
            );
            self::assertSame(200, $result['code']);
            self::assertNull($result['contentType']);
            $document = new DOMDocument();
            self::assertTrue($document->loadHTML($result['body'], LIBXML_NOERROR | LIBXML_NOWARNING));
            $xpath = new DOMXPath($document);
            self::assertSame(1, $xpath->query(
                "//form[@id='frmSearchNotification'][@data-onsubmit='notification/search']"
                . "[@data-action-route='notification/search'][@data-target='#data-table-tblNotifications']"
            )->length);
            $tableBody = "//*[@id='data-table-tblNotifications']//tbody[@id='data-rows-tblNotifications']";
            self::assertSame(1, $xpath->query($tableBody)->length);
            $rows = $xpath->query($tableBody . '/tr[@data-item-id]');
            self::assertSame(count($expected), $rows->length);
            foreach ($expected as $id => $description) {
                $row = $xpath->query($tableBody . "/tr[@data-item-id='$id']")->item(0);
                self::assertNotNull($row);
                self::assertStringContainsString($description, $row->textContent);
            }
        }
    }

    #[Test]
    public function notificationGridOffersDeletionOnlyForEligibleRows(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = new ProfileData();
        $owner = $this->seedUser($pdo, 'notif_grid_owner', 5, $profile);
        $admin = $this->seedUser($pdo, 'notif_grid_admin', 1, $profile, true);
        $ownId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic own', $owner->id, 0, 0, 0);
        $broadcastId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic broadcast', null, 0, 0, 0);
        $stickyId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic sticky', null, 1, 0, 0);
        $adminOnlyId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic protected', $owner->id, 0, 1, 0);
        $token = 'v2.' . bin2hex(random_bytes(32));
        $headers = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_X_CSRF' => $token,
        ];

        foreach ([
            [$owner, [$ownId => true, $broadcastId => false, $stickyId => false]],
            [$admin, [$stickyId => true, $adminOnlyId => true]],
        ] as [$actor, $expected]) {
            $result = $this->dispatchAsUser(
                'get',
                'notification/search',
                $actor,
                $profile,
                server: $headers,
                sessionCsrf: $token
            );
            self::assertSame(200, $result['code']);
            self::assertSame('application/json; charset=utf-8', $result['contentType']);
            $json = $this->decodeJson($result['body']);
            $html = $json['data']['html'] ?? null;
            self::assertIsString($html);
            self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);
            $document = new DOMDocument();
            $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $rows = "//tbody[@id='data-rows-tblNotifications']";
            self::assertSame(1, $xpath->query($rows)->length);

            if ($actor === $owner) {
                self::assertSame(0, $xpath->query(
                    $rows . "/tr[@data-item-id='$adminOnlyId'][not(@data-selection-disabled) or .//button[@data-onclick='notification/delete']]"
                )->length);
            }

            foreach ($expected as $id => $deletable) {
                $row = $xpath->query($rows . "/tr[@data-item-id='$id']")->item(0);
                self::assertNotNull($row);
                self::assertSame(!$deletable, $row->hasAttribute('data-selection-disabled'));
                self::assertSame($deletable ? 1 : 0, $xpath->query(
                    ".//button[@data-onclick='notification/delete']",
                    $row
                )->length);
            }
        }
    }

    #[Test]
    public function notificationDeleteGetRequiresTheCurrentSessionTokenForRowAndSelection(): void
    {
        $pdo = getDbHandler()->getConnection();
        $actor = $this->getUserDataDto();
        $rowId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic CSRF row', $actor->id, 0, 0, 0);
        $bulkId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic CSRF selection', $actor->id, 0, 0, 0);
        $legacyToken = bin2hex(random_bytes(32));
        $sessionToken = $legacyToken;
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $actor,
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $context->method('getCSRF')->willReturnCallback(static function () use (&$sessionToken): string {
            return $sessionToken;
        });
        $context->method('setCSRF')->willReturnCallback(static function (string $token) use (&$sessionToken): void {
            $sessionToken = $token;
        });
        $overrides = [
            Context::class => $context,
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
        ];
        $readRows = static fn() => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();

        $environment = $this->dispatch('get', 'bootstrap/getEnvironment', [], [], $overrides);
        $environmentData = json_decode($environment['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $environment['code']);
        self::assertSame('OK', $environmentData['status'] ?? null);
        $token = $environmentData['data']['csrf'] ?? null;
        self::assertTrue(is_string($token) && preg_match('/^v2\.[a-f0-9]{64}$/D', $token) === 1);
        self::assertTrue($token === $sessionToken);
        $nextEnvironment = $this->dispatch('get', 'bootstrap/getEnvironment', [], [], $overrides);
        $nextEnvironmentData = json_decode($nextEnvironment['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $nextEnvironment['code']);
        self::assertSame('OK', $nextEnvironmentData['status'] ?? null);
        self::assertTrue(($nextEnvironmentData['data']['csrf'] ?? null) === $token);
        $otherToken = 'v2.' . bin2hex(random_bytes(32));

        foreach ([
            ['notification/delete/' . $rowId, [], 'Notification deleted'],
            ['notification/delete', ['items' => [$bulkId]], 'Notifications deleted'],
        ] as [$route, $query, $description]) {
            foreach ([
                [], ['HTTP_X_CSRF' => $otherToken], ['HTTP_X_CSRF' => $legacyToken],
                ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
            ] as $headers) {
                $response = $this->dispatch('get', $route, $query, [], $overrides, $headers);
                self::assertSame(403, $response['code']);
                self::assertTrue($before === $readRows(), 'Rejected requests must preserve notifications');
            }
            $response = $this->dispatch('get', $route, $query, [], $overrides, [
                'HTTP_X_CSRF' => $token,
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ]);
            $this->assertDeletionResponse($response, 'OK', $description);
            $before = $readRows();
        }
        self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM Notification WHERE id IN ($rowId, $bulkId)")->fetchColumn());
    }

    #[Test]
    public function mutatingDeleteAndClearGetActionsRequireCsrf(): void
    {
        $token = 'v2.' . bin2hex(random_bytes(32));
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
            'getCSRF' => $token,
        ]);
        $overrides = [
            Context::class => $context,
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
        ];
        foreach ([
            'account/saveDelete/900001', 'accountFile/delete/900001', 'accountHistoryManager/delete',
            'accountManager/delete', 'authToken/delete', 'category/delete', 'client/delete',
            'customField/delete', 'itemPreset/delete', 'notification/delete', 'plugin/delete',
            'publicLink/delete', 'tag/delete', 'user/delete', 'userGroup/delete', 'userProfile/delete',
            'eventlog/clear', 'track/clear',
        ] as $route) {
            $response = $this->dispatch('get', $route, ['items' => [900001]], [], $overrides);
            self::assertSame(403, $response['code'], $route);
            $body = json_decode($response['body'], true);
            self::assertTrue(
                ($body['status'] ?? null) === 'ERROR' && ($body['description'] ?? null) === 'Invalid request token',
                'The CSRF gate must reject the request before the delete action runs'
            );
        }

        $pdo = getDbHandler()->getConnection();
        $presetId = (int)$pdo->query('SELECT MIN(id) FROM ItemPreset')->fetchColumn();
        self::assertGreaterThan(0, $presetId);
        $response = $this->dispatch('get', 'itemPreset/delete/' . $presetId, [], [], $overrides, [
            'HTTP_X_CSRF' => $token,
        ]);
        $this->assertDeletionResponse($response, 'OK', 'Value deleted');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM ItemPreset WHERE id = ' . $presetId)->fetchColumn());
    }

    #[Test]
    public function deleteGetEnforcesOwnershipAndAtomicSelectionsWithPersistedAudit(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = new ProfileData();
        $owner = $this->seedUser($pdo, 'notif_get_owner', 5, $profile);
        $other = $this->seedUser($pdo, 'notif_get_other', 6, $profile);
        $admin = $this->seedUser($pdo, 'notif_get_admin', 1, $profile, true);
        $rowId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic row', $owner->id, 0, 0, 0);
        $firstBatchId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic batch A', $owner->id, 0, 0, 0);
        $secondBatchId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic batch B', $owner->id, 0, 0, 0);
        $mixedId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic mixed target', $owner->id, 0, 0, 0);
        $stickyId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic sticky', $owner->id, 1, 0, 0);

        $foreignId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic other recipient', $other->id, 0, 0, 0);
        $adminOnlyId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic admin only', $owner->id, 0, 1, 0);
        $broadcastId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic broadcast', null, 0, 0, 0);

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
            server: $server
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
                    server: $server
                );
                $this->assertDeletionResponse($result, 10, 'Session not started or timed out');
                self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Session rejection must preserve notifications and deletion events');
            }
        }

        $missingId = 900001;
        foreach ([$missingId, $stickyId, $foreignId, $adminOnlyId, $broadcastId] as $protectedId) {
            $result = $dispatch('notification/delete/' . $protectedId, [], $owner);
            $this->assertDeletionResponse($result, 'ERROR', 'Notification not found');
            self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Rejected targets must preserve notifications and deletion events');
        }

        foreach ([
            [$owner, [$stickyId]],
            [$owner, [$foreignId]],
            [$owner, [$adminOnlyId]],
            [$owner, [$broadcastId]],
            [$owner, [$missingId, 900002]],
            [$owner, [$mixedId, $stickyId]],
            [$owner, [$mixedId, $foreignId]],
            [$owner, [$mixedId, $adminOnlyId]],
            [$admin, [$mixedId, $missingId]],
            [$admin, [$mixedId, $mixedId]],
        ] as [$actor, $ids]) {
            $result = $dispatch('notification/delete', ['items' => $ids], $actor);
            $this->assertDeletionResponse($result, 'ERROR', 'Error while deleting the notifications');
            self::assertTrue($before === $readRows(), 'Rejected selection must preserve every notification');
            self::assertTrue($auditBefore === $readAudit(), 'Rejected selection must not emit deletion events');
        }

        foreach ([$owner, $admin] as $actor) {
            $empty = $dispatch('notification/delete', ['items' => []], $actor);
            $this->assertDeletionResponse($empty, 'OK', 'Notifications deleted');
            self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Empty selection must preserve notifications and deletion events');
        }

        foreach ([
            [$routes[0], [$rowId], $owner, 'delete.notification', 'Notification deleted', 'Notification deleted' . PHP_EOL . 'Notification: ' . $rowId],
            [$routes[1], [$firstBatchId, $secondBatchId], $owner, 'delete.notification.selection', 'Notifications deleted', 'Notifications deleted'],
            [['notification/delete/' . $stickyId, []], [$stickyId], $admin, 'delete.notification', 'Notification deleted', 'Notification deleted' . PHP_EOL . 'Notification: ' . $stickyId],
            [['notification/delete', ['items' => [$foreignId, $adminOnlyId, $broadcastId]]], [$foreignId, $adminOnlyId, $broadcastId], $admin, 'delete.notification.selection', 'Notifications deleted', 'Notifications deleted'],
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
    public function deletePostAlsoPreservesCrossUserRowsAndRejectedSelections(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = new ProfileData();
        $actor = $this->seedUser($pdo, 'notif_post_actor', 5, $profile);
        $other = $this->seedUser($pdo, 'notif_post_other', 6, $profile);
        $foreignId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic other recipient', $other->id, 0, 0, 0);
        $ownId = $this->seedNotification($pdo, 'Info', 'Test', 'Synthetic own notification', $actor->id, 0, 0, 0);
        $readRows = static fn() => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();

        $single = $this->dispatchAsUser('post', 'notification/delete/' . $foreignId, $actor, $profile);
        $this->assertDeletionResponse($single, 'ERROR', 'Notification not found');
        self::assertTrue($before === $readRows(), 'Rejected POST row deletion must preserve notifications');

        $batch = $this->dispatchAsUser('post', 'notification/delete', $actor, $profile, paramsPost: ['items' => [$ownId, $foreignId]]);
        $this->assertDeletionResponse($batch, 'ERROR', 'Error while deleting the notifications');
        self::assertTrue($before === $readRows(), 'Rejected POST selection must preserve notifications');

        $empty = $this->dispatchAsUser('post', 'notification/delete', $actor, $profile, paramsPost: ['items' => []]);
        $this->assertDeletionResponse($empty, 'OK', 'Notifications deleted');
        self::assertTrue($before === $readRows(), 'Empty POST selection must preserve notifications');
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

        $this->seedNotification($pdo, 'OwnA', 'Accounts', '<b>DESC_OWN_A</b>', $userA->id, 0, 0, 0);
        $this->seedNotification($pdo, 'OwnB', 'Accounts', 'DESC_OWN_B', $userB->id, 0, 0, 0);
        $this->seedNotification($pdo, 'AdmSticky', 'System', 'DESC_ADMIN_STICKY', null, 1, 1, 0);
        $this->seedNotification($pdo, 'AdmUserB', 'System', 'DESC_ADMIN_USER_B', $userB->id, 0, 1, 0);
        $this->seedNotification($pdo, 'NullNonSticky', 'System', 'DESC_NULL_NONSTICKY', null, 0, 0, 0);
        $this->seedNotification($pdo, 'GlobalSticky', 'General', 'DESC_GLOBAL_STICKY', null, 1, 0, 0);
        $this->seedNotification($pdo, 'Checked', 'General', 'DESC_CHECKED_STICKY', null, 1, 0, 1);
        $this->seedNotification($pdo, 'OwnAdmin', 'Accounts', 'DESC_ADMIN_PERSONAL', $admin->id, 0, 0, 0);
        // Give the synthetic rows distinct timestamps for the newest-first response.
        $pdo->exec('UPDATE Notification SET date = id');
        $token = 'v2.' . bin2hex(random_bytes(32));
        $headers = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_X_CSRF' => $token,
        ];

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

        // 2. Admin search (searchForAdmin): omits NullNonSticky (userId IS NULL, onlyAdmin=0, sticky=0), includes AdmUserB
        $adminSearch = $this->dispatchAsUser('get', 'notification/search', $admin, $emptyProfile);
        $adminSearchJson = $this->assertJsonOk($adminSearch);
        $adminHtml = (string)($adminSearchJson['data']['html'] ?? '');
        self::assertStringContainsString('DESC_ADMIN_STICKY', $adminHtml);
        self::assertStringContainsString('DESC_ADMIN_USER_B', $adminHtml);
        self::assertStringContainsString('DESC_GLOBAL_STICKY', $adminHtml);
        self::assertStringNotContainsString('DESC_NULL_NONSTICKY', $adminHtml);
        self::assertStringNotContainsString('DESC_OWN_A', $adminHtml);

        foreach ([
            'ordinary user' => [$userA, ['(General) - DESC_GLOBAL_STICKY', '(Accounts) - DESC_OWN_A']],
            'administrator' => [$admin, [
                '(Accounts) - DESC_ADMIN_PERSONAL',
                '(General) - DESC_GLOBAL_STICKY',
                '(System) - DESC_NULL_NONSTICKY',
                '(System) - DESC_ADMIN_STICKY',
            ]],
        ] as $label => [$actor, $notifications]) {
            $result = $this->dispatchAsUser(
                'get',
                'items/notifications',
                $actor,
                $emptyProfile,
                server: $headers,
                sessionCsrf: $token
            );
            self::assertSame(200, $result['code'], $label);
            self::assertSame('application/json; charset=utf-8', $result['contentType'], $label);
            self::assertSame([
                'status' => 'OK',
                'description' => '',
                'data' => [
                    'message' => "There aren't any pending notifications",
                    'message_has' => 'There are pending notifications: ' . count($notifications),
                    'count' => count($notifications),
                    'notifications' => $notifications,
                    'hash' => sha1(implode('', $notifications)),
                ],
            ], $this->decodeJson($result['body']), $label);
        }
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

        // 1. Non-admin is denied edit and saveEdit.
        foreach ([
            ['get', 'notification/edit/' . $existingCheckedId, []],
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

        $token = 'v2.' . bin2hex(random_bytes(32));
        $ajaxHeaders = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $validHeaders = $ajaxHeaders + ['HTTP_X_CSRF' => $token];
        $editRoute = 'notification/edit/' . $existingCheckedId;

        foreach (['notification/create', $editRoute] as $route) {
            foreach ([
                'non-admin' => [$nonAdmin, $validHeaders, 200, "You don't have permission to do this operation"],
                'missing token' => [$admin, $ajaxHeaders, 500, 'Invalid request token'],
                'invalid token' => [
                    $admin, $ajaxHeaders + ['HTTP_X_CSRF' => 'v2.synthetic-invalid-token'], 500, 'Invalid request token',
                ],
            ] as $label => [$actor, $headers, $code, $description]) {
                $res = $this->dispatchAsUser(
                    'get',
                    $route,
                    $actor,
                    $emptyProfile,
                    server: $headers,
                    sessionCsrf: $token
                );
                self::assertSame($code, $res['code'], "$label $route");
                self::assertSame(
                    ['status' => 'ERROR', 'description' => $description, 'data' => null],
                    $this->decodeJson($res['body']),
                    "$label $route"
                );
            }
        }

        $editForm = $this->dispatchAsUser(
            'get',
            $editRoute,
            $admin,
            $emptyProfile,
            server: $validHeaders,
            sessionCsrf: $token
        );
        $editXpath = $this->assertNotificationFormResponse($editForm, 'notification/saveEdit/' . $existingCheckedId);
        $formPath = "//form[@id='frmNotices']";
        $prefilled = [
            "input[@name='notification_type']/@value" => 'Existing',
            "input[@name='notification_component']/@value" => 'Accounts',
            "textarea[@name='notification_description']" => 'Already checked content',
            "select[@name='notification_user']/option[@selected]/@value" => (string)$nonAdmin->id,
        ];
        foreach ($prefilled as $field => $expected) {
            self::assertSame($expected, $editXpath->evaluate("string($formPath//$field)"), $field);
        }
        self::assertSame(
            1,
            $editXpath->query($formPath . "//input[@name='notification_checkout'][@type='checkbox'][@checked]")->length
        );

        $missingId = 999999;
        $missingEditForm = $this->dispatchAsUser(
            'get',
            'notification/edit/' . $missingId,
            $admin,
            $emptyProfile,
            server: $validHeaders,
            sessionCsrf: $token
        );
        self::assertSame(500, $missingEditForm['code']);
        self::assertSame('application/json; charset=utf-8', $missingEditForm['contentType']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Notification not found', 'data' => null],
            $this->decodeJson($missingEditForm['body'])
        );

        $createForm = $this->dispatchAsUser(
            'get',
            'notification/create',
            $admin,
            $emptyProfile,
            server: $validHeaders,
            sessionCsrf: $token
        );
        $createXpath = $this->assertNotificationFormResponse($createForm, 'notification/saveCreate');
        foreach ([
            "input[@name='notification_type']",
            "input[@name='notification_component']",
            "textarea[@name='notification_description']",
            "select[@name='notification_user']",
        ] as $field) {
            self::assertSame(1, $createXpath->query($formPath . '//' . $field)->length, $field);
        }

        $config = [
            'isLogEnabled' => true,
            'getLogEvents' => ['create.notification'],
        ];
        $readRows = static fn(): array => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.notification' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();
        $auditBefore = $readAudit();

        $createParams = [
            'notification_type' => 'Notice',
            'notification_component' => 'System',
            'notification_description' => 'Created for explicit user',
            'notification_user' => (string)$nonAdmin->id,
        ];
        foreach ([
            'non-admin' => [$nonAdmin, ['HTTP_X_CSRF' => $token], 200, "You don't have permission to do this operation"],
            'missing token' => [$admin, [], 500, 'Invalid request token'],
            'invalid token' => [$admin, ['HTTP_X_CSRF' => 'v2.synthetic-invalid-token'], 500, 'Invalid request token'],
        ] as $label => [$actor, $headers, $code, $description]) {
            $res = $this->dispatchAsUser(
                'post',
                'notification/saveCreate',
                $actor,
                $emptyProfile,
                paramsPost: $createParams,
                configOverrides: $config,
                server: $headers + ['HTTP_ACCEPT' => 'application/json'],
                sessionCsrf: $token
            );
            self::assertSame($code, $res['code'], $label);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($res['body']),
                $label
            );
            self::assertSame($before, $readRows(), $label);
            self::assertSame($auditBefore, $readAudit(), $label);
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
                ),
                configOverrides: $config
            );
            self::assertSame(200, $res['code'], $label);
            self::assertSame(
                ['status' => 'ERROR', 'description' => 'A target  is needed', 'data' => null],
                $this->decodeJson($res['body']),
                $label
            );
            self::assertSame($before, $readRows(), $label);
            self::assertSame($auditBefore, $readAudit(), $label);
        }

        // 3. Explicit notification_user='0' + sticky=1 passes NotificationForm validation and sets userId=0,
        //    then fails MariaDB FK fk_Notification_userId with "Integrity constraint".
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
            ],
            configOverrides: $config
        );
        self::assertSame(200, $fkBroadcastRes['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Integrity constraint', 'data' => null],
            $this->decodeJson($fkBroadcastRes['body'])
        );
        self::assertSame($before, $readRows());
        self::assertSame($auditBefore, $readAudit());

        // 4. Admin creating for an explicit valid recipient persists a new notification in MariaDB.
        $createOkRes = $this->dispatchAsUser(
            'post',
            'notification/saveCreate',
            $admin,
            $emptyProfile,
            paramsPost: $createParams,
            configOverrides: $config,
            server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $token],
            sessionCsrf: $token
        );
        self::assertSame(200, $createOkRes['code']);
        self::assertSame('application/json; charset=utf-8', $createOkRes['contentType']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Notification created', 'data' => null],
            $this->decodeJson($createOkRes['body'])
        );
        $after = $readRows();
        self::assertCount(count($before) + 1, $after);
        self::assertSame($before, array_slice($after, 0, count($before)));
        $created = $after[count($before)];
        self::assertGreaterThan($existingCheckedId, (int)$created['id']);
        self::assertSame('Notice', $created['type']);
        self::assertSame('System', $created['component']);
        self::assertSame('Created for explicit user', $created['description']);
        self::assertSame($nonAdmin->id, (int)$created['userId']);
        self::assertSame('0', (string)$created['checked']);
        self::assertSame('0', (string)$created['sticky']);
        self::assertSame('0', (string)$created['onlyAdmin']);
        self::assertGreaterThan(0, (int)$created['date']);

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('create.notification', $event['action']);
        self::assertSame($admin->id, (int)$event['userId']);
        self::assertSame($admin->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Notification created', $event['description']);

        $editConfig = [
            'isLogEnabled' => true,
            'getLogEvents' => ['edit.notification'],
        ];
        $readEditAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.notification' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $editAuditBefore = $readEditAudit();
        $editParams = [
            'notification_type' => 'ExistingEdited',
            'notification_component' => 'System',
            'notification_description' => 'Updated content resets checked state',
            'notification_user' => (string)$admin->id,
        ];
        $saveEditRoute = 'notification/saveEdit/' . $existingCheckedId;

        foreach ([
            'non-admin' => [$nonAdmin, $validHeaders, [], 200, "You don't have permission to do this operation"],
            'missing token' => [$admin, $ajaxHeaders, [], 500, 'Invalid request token'],
            'invalid token' => [
                $admin, $ajaxHeaders + ['HTTP_X_CSRF' => 'v2.synthetic-invalid-token'], [], 500, 'Invalid request token',
            ],
            'empty recipient' => [$admin, $validHeaders, ['notification_user' => ''], 200, 'A target  is needed'],
            'invalid recipient' => [
                $admin, $validHeaders, ['notification_user' => '0', 'notification_sticky' => 'on'],
                200, 'Integrity constraint',
            ],
        ] as $label => [$actor, $headers, $overrides, $code, $message]) {
            $rejected = $this->dispatchAsUser(
                'post',
                $saveEditRoute,
                $actor,
                $emptyProfile,
                paramsPost: array_replace($editParams, $overrides),
                configOverrides: $editConfig,
                server: $headers,
                sessionCsrf: $token
            );
            self::assertSame($code, $rejected['code'], $label);
            self::assertSame('application/json; charset=utf-8', $rejected['contentType'], $label);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $message, 'data' => null],
                $this->decodeJson($rejected['body']),
                $label
            );
            self::assertSame($after, $readRows(), $label);
            self::assertSame($editAuditBefore, $readEditAudit(), $label);
        }

        // 5. An authorized edit resets checked=1 to checked=0 when notification_checkout is omitted.
        $editRes = $this->dispatchAsUser(
            'post',
            $saveEditRoute,
            $admin,
            $emptyProfile,
            paramsPost: $editParams,
            configOverrides: $editConfig,
            server: $validHeaders,
            sessionCsrf: $token
        );
        self::assertSame(200, $editRes['code']);
        self::assertSame('application/json; charset=utf-8', $editRes['contentType']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Notification updated', 'data' => null],
            $this->decodeJson($editRes['body'])
        );

        $afterEdit = $readRows();
        self::assertCount(count($after), $afterEdit);
        [$editedRow, $unrelatedRow] = $afterEdit;
        self::assertSame($existingCheckedId, (int)$editedRow['id']);
        self::assertSame('ExistingEdited', $editedRow['type']);
        self::assertSame('System', $editedRow['component']);
        self::assertSame('Updated content resets checked state', $editedRow['description']);
        self::assertSame($admin->id, (int)$editedRow['userId']);
        self::assertSame('0', (string)$editedRow['checked']);
        self::assertSame($after[0]['sticky'], $editedRow['sticky']);
        self::assertSame($after[0]['onlyAdmin'], $editedRow['onlyAdmin']);
        self::assertSame($created, $unrelatedRow);

        $editAuditAfter = $readEditAudit();
        self::assertCount(count($editAuditBefore) + 1, $editAuditAfter);
        self::assertSame($editAuditBefore, array_slice($editAuditAfter, 0, count($editAuditBefore)));
        $editEvent = $editAuditAfter[count($editAuditBefore)];
        self::assertSame('edit.notification', $editEvent['action']);
        self::assertSame($admin->id, (int)$editEvent['userId']);
        self::assertSame($admin->login, $editEvent['login']);
        self::assertSame('INFO', $editEvent['level']);
        self::assertSame('Notification updated', $editEvent['description']);

        // 6. Editing non-existent ID returns OK "Notification updated" with 0 affected rows
        $editMissingRes = $this->dispatchAsUser(
            'post',
            'notification/saveEdit/' . $missingId,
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
     * @param array{body: string, code: int, contentType: ?string} $response
     */
    private function assertNotificationFormResponse(array $response, string $saveRoute): DOMXPath
    {
        self::assertSame(200, $response['code']);
        self::assertSame('application/json; charset=utf-8', $response['contentType']);
        $json = $this->decodeJson($response['body']);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);

        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        self::assertSame(1, $xpath->query(
            "//form[@id='frmNotices'][@method='post'][@data-onsubmit='notification/save']"
            . "[@data-route='$saveRoute'][@data-action-next='notification/index']"
        )->length);
        self::assertSame(1, $xpath->query("//button[@type='submit'][@form='frmNotices']")->length);

        return $xpath;
    }

    /**
     * @param array<string, mixed> $paramsGet
     * @param array<string, mixed> $paramsPost
     * @param array<string, mixed> $configOverrides
     * @param array<string, string> $server
     * @return array{body: string, code: int, contentType: ?string}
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
        bool        $useMysqlQueryFactory = false,
        ?string     $sessionCsrf = null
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
            $useMysqlQueryFactory,
            $sessionCsrf
        );
    }

    /**
     * @param array<string, mixed> $paramsGet
     * @param array<string, mixed> $paramsPost
     * @param array<string, mixed> $configOverrides
     * @param array<string, string> $server
     * @return array{body: string, code: int, contentType: ?string}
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
        bool         $useMysqlQueryFactory = false,
        ?string      $sessionCsrf = null
    ): array {
        $context = $this->buildSessionContext($loggedIn, $authCompleted, $user, $profile, $sessionCsrf);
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

        if ($sessionCsrf !== null) {
            $overrides[CsrfHandler::class] = autowire(Csrf::class)->constructorParameter('context', get(Context::class));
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
            'contentType' => $response->headers()->get('Content-Type'),
        ];
    }

    private function buildSessionContext(
        bool         $loggedIn,
        bool         $authCompleted,
        ?UserDto     $user,
        ?ProfileData $profile,
        ?string      $sessionCsrf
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
        $context->method('getCSRF')->willReturn($sessionCsrf);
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
