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
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Infrastructure\Notification\Repositories\Notification as NotificationRepository;
use SP\Infrastructure\User\Repositories\User as UserRepository;
use SP\Infrastructure\User\Repositories\UserProfile as UserProfileRepository;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\NotificationDataGenerator;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\Generators\UserProfileDataGenerator;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed characterization tests for Notification routes (UC-NOTIF-*),
 * cross-user / onlyAdmin / sticky isolation, polling (items/notifications),
 * form broadcast persistence, and partial dismissal and global removal against MariaDB.
 */
#[Group('integration')]
final class NotificationAuthorizationDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const MASTER_PASS = '12345678900';

    #[Test]
    public function webDescriptionsRoundTripThroughRepeatedEditsAndPlainTextSummaries(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $admin = $this->seedUser('notif_author', 1, $profile, true);
        $preview = 'A & <b> &lt; "é" ' . str_repeat('é', 12) . '&';
        $grid = $preview . str_repeat('é', 6) . '&';
        $text = $grid . ' </textarea> &amp; &#65;';
        $draft = [
            'notification_type' => 'Notice',
            'notification_component' => 'System',
            'notification_description' => $text,
            'notification_sticky' => 'on',
        ];
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveCreate', $admin, $profile, [], $draft));
        $id = (int)$pdo->query('SELECT id FROM Notification')->fetchColumn();
        $read = function (string $route) use ($admin, $profile): array {
            return $this->assertJsonOk($this->dispatchAsUser('get', $route, $admin, $profile))['data'];
        };

        for ($edit = 0; $edit < 2; ++$edit) {
            $html = $read('notification/edit/' . $id)['html'];
            self::assertSame(1, preg_match('~<textarea[^>]*id="notification_description"[^>]*>(.*?)</textarea>~s', $html, $matches));
            self::assertSame(htmlspecialchars($text, ENT_QUOTES), $matches[1]);
            $draft['notification_description'] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
            $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveEdit/' . $id, $admin, $profile, [], $draft));
        }
        self::assertSame(
            htmlspecialchars($text, ENT_NOQUOTES),
            $pdo->query('SELECT description FROM Notification WHERE id = ' . $id)->fetchColumn()
        );
        self::assertStringContainsString(htmlspecialchars($text, ENT_QUOTES), $read('notification/view/' . $id)['html']);
        self::assertStringContainsString(
            '<td class="cell-data">' . htmlspecialchars($grid, ENT_QUOTES) . '...</td>',
            $read('notification/search')['html']
        );
        self::assertSame(['(System) - ' . $preview . '...'], $read('items/notifications')['notifications']);
    }

    #[Test]
    public function legacyEventDescriptionsRemainEscapedAndSummariesRemoveGeneratedMarkup(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $admin = $this->seedUser('notif_event', 1, $profile, true);
        $event = '<div class="event-message"><div class="event-description">Request &lt; A & B</div></div>';
        $id = $this->seedNotification('Notice', 'System', $event, null, sticky: true);
        foreach (['notification/view/', 'notification/edit/'] as $route) {
            $data = $this->assertJsonOk($this->dispatchAsUser('get', $route . $id, $admin, $profile))['data'];
            self::assertStringContainsString(htmlspecialchars($event, ENT_QUOTES), $data['html']);
            self::assertStringNotContainsString($event, $data['html']);
        }
        $grid = $this->assertJsonOk($this->dispatchAsUser('get', 'notification/search', $admin, $profile));
        self::assertStringContainsString('<td class="cell-data">Request &amp;lt; A &amp; B</td>', $grid['data']['html']);
        $poll = $this->assertJsonOk($this->dispatchAsUser('get', 'items/notifications', $admin, $profile));
        self::assertSame(['(System) - Request &lt; A & B'], $poll['data']['notifications']);
    }

    #[Test]
    public function markingGlobalReadChangesOnlyTheCurrentRecipientsBadge(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $reader = $this->seedUser('notif_reader', 5, $profile);
        $other = $this->seedUser('notif_other', 6, $profile);
        $id = $this->seedNotification('Global', 'General', 'Shared', null, sticky: true);

        foreach ([$reader, $other] as $user) {
            $poll = $this->dispatchAsUser('get', 'items/notifications', $user, $profile);
            self::assertSame(1, $this->assertJsonOk($poll)['data']['count']);
        }
        foreach (['get', 'post'] as $method) {
            $this->assertJsonOk($this->dispatchAsUser($method, 'notification/check/' . $id, $reader, $profile));
        }
        $poll = $this->dispatchAsUser('get', 'items/notifications', $reader, $profile);
        self::assertSame(0, $this->assertJsonOk($poll)['data']['count']);
        $poll = $this->dispatchAsUser('get', 'items/notifications', $other, $profile);
        self::assertSame(1, $this->assertJsonOk($poll)['data']['count']);
        foreach ([$reader, $other] as $actor) {
            $expected = $actor === $reader ? 'Read' : 'Unread';
            foreach (['notification/search', 'notification/view/' . $id] as $route) {
                $html = $this->assertJsonOk($this->dispatchAsUser('get', $route, $actor, $profile))['data']['html'];
                self::assertStringContainsString('Shared', $html);
                self::assertMatchesRegularExpression('/>\\s*' . $expected . '\\s*</', $html);
                if ($route === 'notification/search') {
                    self::assertSame($actor === $other, str_contains($html, 'data-onclick="notification/check"'));
                }
            }
        }
        self::assertSame([$reader->id], $pdo->query('SELECT recipientId FROM NotificationRead')->fetchAll(PDO::FETCH_COLUMN));
    }

    #[Test]
    public function anonymousAndIncompleteSessionsAreRejectedAcrossNotificationAndPollingRoutes(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');

        $victim = $this->seedUser('notif_gate_victim', 5, new ProfileData());
        $seedId = $this->seedNotification('Alert', 'Accounts', 'Sensitive gate target description', $victim->id);

        $emptyProfile = new ProfileData();
        $incompleteUser = $this->seedUser('notif_gate_incomplete', 5, $emptyProfile);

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
                ['post', 'notification/dismiss/' . $seedId, [], []],
                ['post', 'notification/dismiss', [], ['items' => [$seedId]]],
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
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
    }

    #[Test]
    public function nonAdminCannotViewOrMarkOtherRecipientsNotifications(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');

        $emptyProfile = new ProfileData();
        $userA = $this->seedUser('notif_actor_a', 5, $emptyProfile);
        $userB = $this->seedUser('notif_victim_b', 6, $emptyProfile);

        $nPrivateB = $this->seedNotification('PrivateB', 'Accounts', 'SECRET_USER_B_NOTICE_TEXT', $userB->id);
        $nOnlyAdmin = $this->seedNotification('AdminOnly', 'System', 'SECRET_ONLY_ADMIN_NOTICE_TEXT', null, onlyAdmin: true);
        foreach ([$nPrivateB, $nOnlyAdmin, 999999] as $id) {
            $view = $this->dispatchAsUser('get', 'notification/view/' . $id, $userA, $emptyProfile);
            self::assertSame(500, $view['code']);
            $check = $this->dispatchAsUser('get', 'notification/check/' . $id, $userA, $emptyProfile);
            foreach ([$view, $check] as $result) {
                $json = $this->decodeJson($result['body']);
                self::assertSame('ERROR', $json['status']);
                self::assertSame('Notification not found', $json['description']);
                self::assertStringNotContainsString('SECRET_', $result['body']);
            }
        }
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
        $this->assertJsonOk($this->dispatchAsUser('get', 'notification/check/' . $nPrivateB, $userB, $emptyProfile));
        self::assertSame($userB->id, (int)$pdo->query('SELECT recipientId FROM NotificationRead')->fetchColumn());
    }

    #[Test]
    public function dismissalIsPersonalAndCannotHideStickyNotices(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $owner = $this->seedUser('notif_owner', 5, $profile);
        $admin = $this->seedUser('notif_actor', 6, $profile, true);
        $other = $this->seedUser('notif_admin', 1, $profile, true);
        $private = $this->seedNotification('Private', 'Accounts', 'Private text', $owner->id);
        $shared = $this->seedNotification('Restricted', 'System', 'Admin text', null, onlyAdmin: true);
        $sticky = $this->seedNotification('Sticky', 'System', 'Sticky text', null, sticky: true);

        foreach ([
            ['get', $owner, $private],
            ['post', $admin, $private],
            ['post', $owner, $shared],
            ['post', $admin, $sticky],
            ['post', $owner, $sticky],
        ] as [$method, $actor, $id]) {
            $result = $this->dispatchAsUser($method, 'notification/dismiss/' . $id, $actor, $profile);
            self::assertSame('ERROR', $this->decodeJson($result['body'])['status']);
        }
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/dismiss/' . $private, $owner, $profile));
        $response = $this->dispatchAsUser('post', 'notification/dismiss', $admin, $profile, [], [
            'items' => [$private, $shared, (string)$shared, $sticky, 999999, [$sticky]], 'recipientId' => $other->id,
        ]);
        $json = $this->decodeJson($response['body']);
        self::assertSame('WARNING', $json['status']);
        self::assertSame('Completed %1$d of %2$d notifications. The rest were unchanged.', $json['description']);
        self::assertSame(['succeeded' => 1, 'failed' => 4, 'ids' => [$shared]], $json['data']);
        foreach ([$owner, $admin, $other] as $user) {
            $poll = $this->assertJsonOk($this->dispatchAsUser('get', 'items/notifications', $user, $profile));
            self::assertSame($user === $other ? 2 : 1, $poll['data']['count']);
            $grid = $this->assertJsonOk($this->dispatchAsUser('get', 'notification/search', $user, $profile));
            self::assertStringContainsString('Sticky text', $grid['data']['html']);
            self::assertStringNotContainsString('Private text', $grid['data']['html']);
            self::assertSame($user === $other, str_contains($grid['data']['html'], 'Admin text'));
        }
        foreach (['view', 'check', 'dismiss'] as $action) {
            $res = $this->dispatchAsUser('post', 'notification/' . $action . '/' . $shared, $admin, $profile);
            self::assertSame('ERROR', $this->decodeJson($res['body'])['status']);
        }
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM NotificationDismissal')->fetchColumn());
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRemoval')->fetchColumn());
    }

    #[Test]
    public function globalRemovalRequiresPermissionAndAnEligibleAudience(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $owner = $this->seedUser('notif_owner', 5, $profile);
        $actor = $this->seedUser('notif_actor', 6, $profile);
        $admin = $this->seedUser('notif_admin', 1, $profile, true);
        $private = $this->seedNotification('Private', 'Accounts', 'Private text', $owner->id);
        $shared = $this->seedNotification('Shared', 'System', 'Sticky row', null, sticky: true);
        $restricted = $this->seedNotification('Admin', 'System', 'Admin only', null, onlyAdmin: true);

        foreach ([
            ['post', $actor, '/' . $private, ['admin' => '1']],
            ['post', $owner, '/' . $private, []],
            ['post', $actor, '', ['items' => [$private, $restricted]]],
            ['post', $admin, '/' . $private, []],
            ['get', $admin, '/' . $shared, []],
            ['post', $admin, '', ['items' => []]],
        ] as [$method, $user, $suffix, $body]) {
            $result = $this->dispatchAsUser($method, 'notification/delete' . $suffix, $user, $profile, [], $body);
            self::assertSame('ERROR', $this->decodeJson($result['body'])['status']);
        }
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/check/' . $shared, $owner, $profile));
        $response = $this->dispatchAsUser('post', 'notification/delete', $admin, $profile, [], [
            'items' => [$private, $restricted, $restricted, 999999, $shared . 'bad'],
        ]);
        $json = $this->decodeJson($response['body']);
        self::assertSame('WARNING', $json['status']);
        self::assertSame('Completed %1$d of %2$d notifications. The rest were unchanged.', $json['description']);
        self::assertSame(['succeeded' => 1, 'failed' => 3, 'ids' => [$restricted]], $json['data']);
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/delete/' . $shared, $admin, $profile));
        self::assertSame(3, (int)$pdo->query('SELECT COUNT(*) FROM Notification')->fetchColumn());
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRemoval')->fetchColumn());
        foreach ([$owner, $admin] as $user) {
            $res = $this->dispatchAsUser('get', 'notification/view/' . $shared, $user, $profile);
            self::assertSame('ERROR', $this->decodeJson($res['body'])['status']);
        }
        $this->assertJsonOk($this->dispatchAsUser('get', 'notification/view/' . $private, $owner, $profile));
    }

    #[Test]
    public function searchAndPollingAgreeOnExplicitRecipientsAndRestrictedBroadcasts(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');

        $emptyProfile = new ProfileData();
        $userA = $this->seedUser('notif_vis_a', 5, $emptyProfile);
        $userB = $this->seedUser('notif_vis_b', 6, $emptyProfile);
        $admin = $this->seedUser('notif_vis_admin', 1, $emptyProfile, true);

        $this->seedNotification('OwnA', 'Accounts', 'DESC_OWN_A', $userA->id);
        $this->seedNotification('OwnB', 'Accounts', 'DESC_OWN_B', $userB->id);
        $this->seedNotification('AdmSticky', 'System', 'DESC_ADMIN_STICKY', null, sticky: true, onlyAdmin: true);
        $this->seedNotification('AdmUserB', 'System', 'DESC_ADMIN_USER_B', $userB->id, onlyAdmin: true);
        $this->seedNotification('NullNonSticky', 'System', 'DESC_NULL_NONSTICKY', null);
        $this->seedNotification('GlobalSticky', 'General', 'DESC_GLOBAL_STICKY', null, sticky: true);

        foreach ([$userA, $userB, $admin] as $actor) {
            $search = $this->dispatchAsUser('get', 'notification/search', $actor, $emptyProfile);
            $html = $this->assertJsonOk($search)['data']['html'];
            $poll = $this->assertJsonOk($this->dispatchAsUser('get', 'items/notifications', $actor, $emptyProfile));
            self::assertSame(2, $poll['data']['count']);
            foreach ([$html, implode(' | ', $poll['data']['notifications'])] as $text) {
                self::assertStringContainsString('DESC_GLOBAL_STICKY', $text);
                self::assertStringNotContainsString('DESC_NULL_NONSTICKY', $text);
                self::assertStringNotContainsString('DESC_ADMIN_USER_B', $text);
                foreach (['DESC_OWN_A' => $userA, 'DESC_OWN_B' => $userB, 'DESC_ADMIN_STICKY' => $admin] as $label => $recipient) {
                    self::assertSame($recipient === $actor, str_contains($text, $label), $label);
                }
            }
        }
    }

    #[Test]
    public function onlyAdminsManageAudiencesAndEditsPreserveOtherRecipientsReadState(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');

        $emptyProfile = new ProfileData();
        $nonAdmin = $this->seedUser('notif_mgmt_nonadmin', 5, $emptyProfile);
        $admin = $this->seedUser('notif_mgmt_admin', 1, $emptyProfile, true);

        $existingId = $this->seedNotification('Existing', 'Accounts', 'Existing content', $nonAdmin->id);

        // 1. Non-admin is denied create, edit, saveCreate, saveEdit
        foreach ([
            ['get', 'notification/create', []],
            ['get', 'notification/edit/' . $existingId, []],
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
                'notification/saveEdit/' . $existingId,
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

        $draft = [
            'notification_type' => 'Notice',
            'notification_component' => 'System',
            'notification_description' => 'Shared announcement',
        ];
        foreach ([
            ['notification_user' => ''],
            ['notification_user' => 'invalid', 'notification_sticky' => 'on'],
            ['notification_user' => ['1'], 'notification_sticky' => 'on'],
        ] as $invalid) {
            foreach (['notification/saveCreate', 'notification/saveEdit/' . $existingId] as $route) {
                $res = $this->dispatchAsUser('post', $route, $admin, $emptyProfile, [], $draft + $invalid);
                self::assertSame('A target  is needed', $this->decodeJson($res['body'])['description']);
                self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM Notification')->fetchColumn());
                self::assertSame('Existing content', $pdo->query('SELECT description FROM Notification')->fetchColumn());
            }
        }
        foreach (['', '0'] as $value) {
            $create = $this->dispatchAsUser('post', 'notification/saveCreate', $admin, $emptyProfile, [], $draft + [
                'notification_user' => $value,
                'notification_sticky' => 'on',
                'notification_checkout' => 'on',
            ]);
            $this->assertJsonOk($create, 'Notification created');
        }
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE userId IS NULL AND sticky = 1')->fetchColumn());
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead WHERE recipientId = ' . $admin->id)->fetchColumn());
        $this->assertJsonOk($this->dispatchAsUser('get', 'notification/check/' . $existingId, $nonAdmin, $emptyProfile));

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
                'notification_checkout' => 'on',
                'notification_sticky' => 'on',
                'notification_onlyadmin' => 'on',
            ]
        );
        $this->assertJsonOk($createOkRes, 'Notification created');
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE sticky = 0 AND onlyAdmin = 0')->fetchColumn());
        self::assertSame(3, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
        self::assertSame(
            2,
            (int)$pdo->query('SELECT COUNT(*) FROM Notification WHERE userId = ' . $nonAdmin->id)->fetchColumn()
        );

        // An administrative edit cannot change the targeted recipient’s receipt.
        $editRes = $this->dispatchAsUser(
            'post',
            'notification/saveEdit/' . $existingId,
            $admin,
            $emptyProfile,
            [],
            [
                'notification_type' => 'ExistingEdited',
                'notification_component' => 'Accounts',
                'notification_description' => 'Updated content preserves read state',
                'notification_user' => (string)$nonAdmin->id,
            ]
        );
        $this->assertJsonOk($editRes, 'Notification updated');

        $editedRow = $pdo->query(
            'SELECT type, description FROM Notification WHERE id = ' . $existingId
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($editedRow);
        self::assertSame('ExistingEdited', $editedRow['type']);
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead WHERE recipientId = ' . $nonAdmin->id)->fetchColumn());
        self::assertSame('Updated content preserves read state', $editedRow['description']);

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

    #[Test]
    public function adminOnlyReceiptsSurviveAudienceChangesAndRespectPendingUpgrade(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('DELETE FROM Notification');
        $profile = new ProfileData();
        $admin = $this->seedUser('notif_owner', 1, $profile, true);
        $peer = $this->seedUser('notif_peer', 1, $profile, true);
        $user = $this->seedUser('notif_new', 5, $profile);
        $draft = [
            'notification_type' => 'Notice',
            'notification_component' => 'System',
            'notification_description' => 'Restricted notice',
            'notification_user' => '',
            'notification_onlyadmin' => 'on',
        ];
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveCreate', $admin, $profile, [], $draft));
        $id = (int)$pdo->query('SELECT id FROM Notification')->fetchColumn();
        foreach (['notification/search', 'notification/check/' . $id, 'items/notifications'] as $route) {
            $res = $this->dispatchAsUser('get', $route, $admin, $profile, [], [], ['getDatabaseVersion' => '400.26120201']);
            self::assertSame(302, $res['code']);
        }
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
        $this->assertJsonOk($this->dispatchAsUser('get', 'notification/check/' . $id, $admin, $profile));
        $count = function (UserDto $actor) use ($profile): int {
            $res = $this->dispatchAsUser('get', 'items/notifications', $actor, $profile);
            return $this->assertJsonOk($res)['data']['count'];
        };
        self::assertSame([0, 1, 0], array_map($count, [$admin, $peer, $user]));
        $targeted = array_replace($draft, ['notification_user' => (string)$user->id]);
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveEdit/' . $id, $admin, $profile, [], $targeted));
        self::assertSame([0, 0, 1], array_map($count, [$admin, $peer, $user]));
        $denied = $this->dispatchAsUser('get', 'notification/check/' . $id, $admin, $profile);
        self::assertSame('ERROR', $this->decodeJson($denied['body'])['status']);
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveEdit/' . $id, $admin, $profile, [], $draft));
        self::assertSame([0, 1, 0], array_map($count, [$admin, $peer, $user]));
        $pdo->exec('DELETE FROM Notification');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM NotificationRead')->fetchColumn());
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
        } catch (\Klein\Exceptions\LockedResponseException $exception) {
            if (!isset($configOverrides['getDatabaseVersion'])) {
                throw $exception;
            }
            self::assertStringContainsString('upgrade', (string)$container->get(Response::class)->headers()->get('Location'));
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
        string      $login,
        int         $userGroupId,
        ProfileData $profile,
        bool        $isAdminApp = false
    ): UserDto {
        $events = self::createStub(EventDispatcherInterface::class);
        $profiles = new UserProfileRepository($this->db, $this->dbContext, $events, $this->queryFactory);
        $profileModel = UserProfileDataGenerator::buildNamedProfile('Profile ' . $login, $profile);
        $profileId = $profiles->create($profileModel)->getLastId();

        $users = new UserRepository($this->db, $this->dbContext, $events, $this->queryFactory);
        $user = UserDataGenerator::buildActiveUser($login, $userGroupId, $profileId, $isAdminApp);
        $userId = $users->create($user)->getLastId();

        return UserDto::fromModel($users->getById($userId)->getData(User::class));
    }

    private function seedNotification(
        string $type,
        string $component,
        string $description,
        ?int   $userId,
        bool   $sticky = false,
        bool   $onlyAdmin = false
    ): int {
        $notifications = new NotificationRepository(
            $this->db,
            $this->dbContext,
            self::createStub(EventDispatcherInterface::class),
            $this->queryFactory
        );

        $notice = NotificationDataGenerator::buildNotice($type, $component, $description, $userId, $sticky, $onlyAdmin);

        return $notifications->create($notice)->getLastId();
    }

    #[Test]
    public function webMetadataRoundTripsThroughGridSearchAndRepeatedEdits(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = new ProfileData();
        $admin = $this->seedUser('notif_metadata', 1, $profile, true);
        $type = 'R&D <b> "&lt;"';
        $prefix = 'A & B ' . str_repeat('é', 30) . '&';
        $component = $prefix . ' &amp; &#65;';
        $draft = [
            'notification_type' => $type,
            'notification_component' => $component,
            'notification_description' => 'Metadata roundtrip',
            'notification_sticky' => 'on',
        ];
        $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveCreate', $admin, $profile, [], $draft));
        $id = (int)$pdo->query("SELECT id FROM Notification WHERE description = 'Metadata roundtrip'")->fetchColumn();
        self::assertGreaterThan(0, $id);

        for ($edit = 0; $edit <= 2; ++$edit) {
            $index = $this->dispatchAsUser('get', 'notification/index', $admin, $profile);
            self::assertSame(200, $index['code']);
            $search = $this->assertJsonOk(
                $this->dispatchAsUser('get', 'notification/search', $admin, $profile, ['search' => 'R&D'])
            );
            foreach ([$index['body'], $search['data']['html']] as $html) {
                self::assertStringContainsString('<td class="cell-data">' . htmlspecialchars($type, ENT_QUOTES) . '</td>', $html);
                self::assertStringContainsString('<td class="cell-data">' . htmlspecialchars($prefix, ENT_QUOTES) . '...</td>', $html);
            }
            $poll = $this->assertJsonOk($this->dispatchAsUser('get', 'items/notifications', $admin, $profile));
            self::assertContains('(' . $component . ') - Metadata roundtrip', $poll['data']['notifications']);

            $route = $edit < 2 ? 'notification/edit/' : 'notification/view/';
            $dialog = $this->assertJsonOk($this->dispatchAsUser('get', $route . $id, $admin, $profile));
            foreach (['notification_type' => $type, 'notification_component' => $component] as $name => $text) {
                $pattern = '~<input[^>]*name="' . $name . '"[^>]*value="([^"]*)"~';
                self::assertSame(1, preg_match($pattern, $dialog['data']['html'], $matches));
                self::assertSame(htmlspecialchars($text, ENT_QUOTES), $matches[1]);
                $draft[$name] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
            }
            if ($edit < 2) {
                $this->assertJsonOk($this->dispatchAsUser('post', 'notification/saveEdit/' . $id, $admin, $profile, [], $draft));
            }
        }
    }
}
