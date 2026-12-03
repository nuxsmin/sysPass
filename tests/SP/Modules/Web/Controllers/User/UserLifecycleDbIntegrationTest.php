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

namespace SP\Tests\Modules\Web\Controllers\User;

use Error;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP characterization tests for User, UserGroup, UserProfile, and UserSettingsGeneral:
 * - User\SaveEditController failing on real DB NOT NULL `pass` column (`UserRepository::update()` sets pass = NULL)
 * - UserForm::isDemo() calling undefined UserDto::getIsAdminApp() in demo mode on user id=2
 * - User\DeleteController and UserProfile\DeleteController cascades on UserToUserGroup & ItemPreset
 * - UserGroupViewBase / UserProfileViewBase `$this->view->isView === true` omitting disabled/readonly/usedBy
 * - UserGroup\SaveCreateController failing on duplicate users (`UNIQUE KEY uk_UserToUserGroup_01`) and non-numeric user IDs
 * - UserSettingsGeneral\SaveController persisting arbitrary unvalidated theme, lang, and negative resultsPerPage
 */
#[Group('integration')]
final class UserLifecycleDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private array $configOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configOverrides = [];
    }

    /**
     * Characterization:
     * 1) UserRepository::checkDuplicatedOnUpdate() omits outer parentheses around its OR clauses after `WHERE id <> :id`,
     *    so any non-LDAP edit preserving the user's own email matches row 3 itself -> `'Duplicated user login/email'`.
     * 2) Even with a fresh unused email, UserForm omits `pass` during USER_EDIT, so UserRepository::update() binds NULL
     *    to NOT NULL `User.pass` -> QueryException (`'Error while updating the user'`).
     * 3) When `isDemoEnabled = true` and `$id = 2`, UserForm::isDemo() calls undefined `$userData->getIsAdminApp()`
     *    before reaching DB persistence, producing HTTP 500 Internal error.
     */
    #[Test]
    public function userSaveEditFailsOnNotNullPassConstraintAndCrashesOnDemoUserTwo(): void
    {
        $selfDupEdit = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Updated User A',
            'login' => 'user_a',
            'email' => 'user_a@syspass.org',
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ]);

        $selfDupJson = json_decode($selfDupEdit['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $selfDupJson['status']);
        self::assertSame('Duplicated user login/email', $selfDupJson['description']);
        self::assertSame('User A', $this->fetchValue('SELECT name FROM User WHERE id = 3'));

        $editResult = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Updated User A',
            'login' => 'user_a',
            'email' => 'unique_user_a@syspass.org',
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ]);

        $editJson = json_decode($editResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $editJson['status']);
        self::assertStringContainsString('SQLSTATE[HY093]', $editJson['description']);
        self::assertSame('User A', $this->fetchValue('SELECT name FROM User WHERE id = 3'));

        $this->configOverrides = ['isDemoEnabled' => true];

        $demoResult = $this->dispatch('post', 'user/saveEdit/2', [], [
            'name' => 'Demo Edited',
            'login' => 'demo',
            'email' => 'demo@syspass.org',
            'userprofile_id' => 2,
            'usergroup_id' => 2,
        ]);

        self::assertSame(500, $demoResult['code']);
        $demoJson = json_decode($demoResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $demoJson['status']);
        self::assertSame('Internal error', $demoJson['description']);
        self::assertSame('sysPass demo', $this->fetchValue('SELECT name FROM User WHERE id = 2'));
    }

    #[Test]
    public function userAndUnusedUserProfileDeletionsCascadeItemPresetRows(): void
    {
        $pdo = getDbHandler()->getConnection();

        self::assertNotNull($this->fetchValue('SELECT id FROM ItemPreset WHERE id = 4 AND userId = 2'));
        self::assertNotNull($this->fetchValue('SELECT id FROM ItemPreset WHERE id = 5 AND userProfileId = 3'));

        // User id=2 has Notification id=1 (fk_Notification_userId does not cascade), so deletion fails initially
        $blockedDelete = $this->dispatch('post', 'user/delete/2');
        $blockedJson = json_decode($blockedDelete['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $blockedJson['status']);
        self::assertSame('Integrity constraint', $blockedJson['description']);
        self::assertSame(2, (int)$this->fetchValue('SELECT id FROM User WHERE id = 2'));

        // Once User's Notification rows are removed, user/delete/2 succeeds and cascades ItemPreset id=4
        $pdo->exec('DELETE FROM Notification WHERE userId = 2');
        $deleteUser = $this->dispatch('post', 'user/delete/2');
        $this->assertJsonOk($deleteUser, 'User deleted');
        self::assertFalse($pdo->query('SELECT id FROM User WHERE id = 2')->fetchColumn());
        self::assertFalse($pdo->query('SELECT id FROM ItemPreset WHERE id = 4')->fetchColumn());

        // Fixture UserProfile id=3 ('Usuarios') is not referenced by any fixture User row, so delete succeeds and cascades ItemPreset 5
        $deleteProfile = $this->dispatch('post', 'userProfile/delete/3');
        $this->assertJsonOk($deleteProfile, 'Profile deleted');
        self::assertFalse($pdo->query('SELECT id FROM UserProfile WHERE id = 3')->fetchColumn());
        self::assertFalse($pdo->query('SELECT id FROM ItemPreset WHERE id = 5')->fetchColumn());
    }

    #[Test]
    public function userDeleteGetEnforcesAccessPreservesRejectedUsersAndAuditsSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $this->configOverrides = [
            'isLogEnabled' => true,
            'getLogEvents' => ['delete.user', 'delete.user.selection'],
        ];
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
        ];
        $unprivilegedUser = $this->getUserDataDto()->mutate([
            'id' => 3,
            'login' => 'user_a',
            'isAdminApp' => false,
            'isAdminAcc' => false,
        ]);
        $unprivileged = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $unprivilegedUser,
            'getUserProfile' => new ProfileData(),
        ]);
        $anonymous = self::createConfiguredStub(SessionContext::class, ['getUserData' => new UserDto()]);
        $incomplete = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
        ]);

        $ids = $this->seedUserDeletionTargets($pdo);
        [$rowId, $firstBatchId, $secondBatchId] = $ids;
        $readState = static fn() => [
            'User' => $pdo->query('SELECT * FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'ItemPreset' => $pdo->query('SELECT * FROM ItemPreset ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'UserToUserGroup' => $pdo->query('SELECT * FROM UserToUserGroup ORDER BY userId, userGroupId')->fetchAll(PDO::FETCH_ASSOC),
            'CustomFieldData' => $pdo->query('SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId')->fetchAll(PDO::FETCH_ASSOC),
            'Notification' => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $readAudit = static fn() => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN ('delete.user', 'delete.user.selection') ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $stateBefore = $readState();
        $auditBefore = $readAudit();
        $jsonRequest = ['HTTP_ACCEPT' => 'application/json'];
        $routes = [
            ['user/delete/' . $rowId, []],
            ['user/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ];

        foreach ($routes as [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $unprivileged], $jsonRequest);
            $this->assertUserDeleteResponse($result, 'ERROR', "You don't have permission to do this operation");
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'ACL denial must preserve user state and deletion events');

            foreach ([$anonymous, $incomplete] as $context) {
                $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                $this->assertUserDeleteResponse($result, 10, 'Session not started or timed out', []);
                self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Session rejection must preserve user state and deletion events');
            }
        }

        // Fixture user 2 is referenced by a notification that does not cascade on deletion.
        foreach ([
            ['user/delete/2', []],
            ['user/delete', ['items' => [$firstBatchId, 2]]],
        ] as [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $json = json_decode($result['body'], true);
            self::assertSame(200, $result['code']);
            self::assertTrue(
                ($json['status'] ?? null) === 'ERROR'
                    && ($json['description'] ?? null) === 'Integrity constraint'
                    && is_string($json['data'] ?? null) && str_contains($json['data'], 'fk_Notification_userId'),
                'GET deletion of a referenced user must report the notification integrity constraint'
            );
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Foreign-key rejection must preserve all selected users, their dependents and deletion events');
        }

        $deletions = [
            [$routes[0], [$rowId], 'delete.user', 'User deleted', 'User deleted' . PHP_EOL . 'User: ' . $rowId],
            [$routes[1], [$firstBatchId, $secondBatchId], 'delete.user.selection', 'Users deleted', 'Users deleted'],
        ];
        foreach ($deletions as [[$route, $query], $deletedIds, $action, $message, $description]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $this->assertUserDeleteResponse($result, 'OK', $message);
            foreach (['User' => 'id', 'ItemPreset' => 'userId', 'UserToUserGroup' => 'userId'] as $table => $column) {
                $stateBefore[$table] = array_values(array_filter(
                    $stateBefore[$table],
                    static fn(array $row): bool => !in_array((int)$row[$column], $deletedIds, true)
                ));
            }
            $stateBefore['CustomFieldData'] = array_values(array_filter(
                $stateBefore['CustomFieldData'],
                static fn(array $row): bool => (int)$row['moduleId'] !== AclActionsInterface::USER
                    || !in_array((int)$row['itemId'], $deletedIds, true)
            ));
            self::assertTrue($stateBefore === $readState(), 'GET success must remove only the selected users, memberships, presets and user fields');

            $events = $readAudit();
            self::assertCount(count($auditBefore) + 1, $events);
            self::assertTrue($auditBefore === array_slice($events, 0, count($auditBefore)), 'Existing audit events must be preserved');
            $event = $events[count($auditBefore)];
            self::assertTrue(
                $event['action'] === $action && (int)$event['userId'] === 1 && $event['login'] === 'admin'
                    && $event['level'] === 'INFO' && $event['description'] === $description,
                'Deletion audit must identify the actor and record the expected row or selection event'
            );
            $auditBefore = $events;
        }
    }

    /** @return list<int> */
    private function seedUserDeletionTargets(PDO $pdo): array
    {
        $user = $pdo->prepare(
            'INSERT INTO User (name, login, userGroupId, userProfileId, pass, hashSalt) VALUES (?, ?, 1, 1, ?, ?)'
        );
        $preset = $pdo->prepare("INSERT INTO ItemPreset (type, userId, hash) VALUES ('sessionTimeout', ?, ?)");
        $membership = $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, 2)');
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic user field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::USER]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        $field->execute([AclActionsInterface::USER, 2, $definitionId, 'synthetic-protected-field']);

        $ids = [];
        foreach (['row', 'batch_a', 'batch_b'] as $label) {
            $user->execute(['Synthetic user ' . $label, 'synthetic_delete_' . $label, 'synthetic-pass', 'synthetic-salt']);
            $id = (int)$pdo->lastInsertId();
            $ids[] = $id;
            $preset->execute([$id, 'synthetic-user-preset-' . $label]);
            $membership->execute([$id]);
            $field->execute([AclActionsInterface::USER, $id, $definitionId, 'synthetic-field']);
        }
        return $ids;
    }

    private function assertUserDeleteResponse(array $result, string|int $status, string $description, ?array $data = null): void
    {
        self::assertSame(200, $result['code']);
        $expected = ['status' => $status, 'description' => $description, 'data' => $data];
        if ($status === 10) {
            $expected['messages'] = [];
        }
        self::assertTrue(json_decode($result['body'], true) === $expected, 'GET user deletion must return the expected response envelope');
    }

    /**
     * - UserGroupViewBase omits `disabled`/`readonly` on input elements in `userGroup/view/1`.
     * - UserProfileViewBase evaluates `$this->view->isView === true` in `setViewData()`,
     *   rendering bare `disabled`/`readonly` attributes and populating `usedBy` for profile id=1 (4 users).
     */
    #[Test]
    public function userGroupViewOmitsDisabledReadonlyWhileProfileViewRendersAttrsAndUsedBy(): void
    {
        $groupView = $this->dispatch('get', 'userGroup/view/1');
        $groupJson = $this->assertJsonOk($groupView);
        $groupHtml = $groupJson['data']['html'] ?? '';

        self::assertStringContainsString('Admins', $groupHtml);
        self::assertStringNotContainsString('disabled="disabled"', $groupHtml);
        self::assertStringNotContainsString('readonly="readonly"', $groupHtml);
        self::assertStringNotContainsString('readonly>', $groupHtml);

        $profileView = $this->dispatch('get', 'userProfile/view/1');
        $profileJson = $this->assertJsonOk($profileView);
        $profileHtml = $profileJson['data']['html'] ?? '';

        self::assertStringContainsString('Admin', $profileHtml);
        self::assertStringContainsString('disabled/>', $profileHtml);
        self::assertStringContainsString('readonly>', $profileHtml);
        self::assertDoesNotMatchRegularExpression('/<ul class="mdl-list">\s*<\/ul>/', $profileHtml);
        self::assertStringContainsString('admin', $profileHtml);
        self::assertStringContainsString('user_a', $profileHtml);
        self::assertStringContainsString('user_b', $profileHtml);
        self::assertStringContainsString('user_c', $profileHtml);
    }

    #[Test]
    public function userGroupSaveCreateFailsOnDuplicateUserIdsAndNonNumericUserIds(): void
    {
        $pdo = getDbHandler()->getConnection();

        $dupResult = $this->dispatch('post', 'userGroup/saveCreate', [], [
            'name' => 'Dup Members Group',
            'description' => 'Should hit uk_UserToUserGroup_01',
            'users' => ['1', '1'],
        ]);

        $dupJson = json_decode($dupResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $dupJson['status']);
        self::assertSame('Integrity constraint', $dupJson['description']);
        self::assertFalse($pdo->query("SELECT id FROM UserGroup WHERE name = 'Dup Members Group'")->fetchColumn());

        $typeErrResult = $this->dispatch('post', 'userGroup/saveCreate', [], [
            'name' => 'String User Group',
            'description' => 'Non-numeric user id triggers TypeError in strict UserToUserGroup::add, wrapped in Rollback',
            'users' => ['abc'],
        ]);

        self::assertSame(200, $typeErrResult['code']);
        $typeErrJson = json_decode($typeErrResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $typeErrJson['status']);
        self::assertSame('Rollback', $typeErrJson['description']);
        self::assertFalse($pdo->query("SELECT id FROM UserGroup WHERE name = 'String User Group'")->fetchColumn());
    }

    #[Test]
    public function userSettingsGeneralPersistsArbitraryUnvalidatedThemeLangAndNegativeResultsPerPage(): void
    {
        $context = $this->getContext();

        $result = $this->dispatch(
            'post',
            'userSettingsGeneral/save',
            [],
            [
                'usertheme' => '../../nonexistent-theme',
                'userlang' => 'xx_INVALID',
                'resultsperpage' => -5,
            ],
            [
                Context::class => $context,
                SessionContext::class => $context,
            ]
        );

        $this->assertJsonOk($result, 'Preferences updated');

        $blob = (string)$this->fetchValue('SELECT preferences FROM User WHERE id = 1');
        $prefs = json_decode($blob, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('../../nonexistent-theme', $prefs['theme']);
        self::assertSame('xx_INVALID', $prefs['lang']);
        self::assertSame(-5, $prefs['resultsPerPage']);
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->configOverrides);
    }
}
