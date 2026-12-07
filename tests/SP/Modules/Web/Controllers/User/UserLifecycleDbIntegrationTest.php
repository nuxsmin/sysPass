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

use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use SP\Core\Acl\Acl;
use SP\Core\Crypt\Csrf;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Adapters\HashServiceAdapter;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP characterization tests for User, UserGroup, UserProfile, and UserSettingsGeneral:
 * - User profile edits preserving credentials and checking duplicate identities
 * - Demo-mode rejection of edits to the protected demo user
 * - User\DeleteController and UserProfile\DeleteController cascades on UserToUserGroup & ItemPreset
 * - UserGroupViewBase / UserProfileViewBase `$this->view->isView === true` omitting disabled/readonly/usedBy
 * - UserGroup\SaveCreateController failing on duplicate users (`UNIQUE KEY uk_UserToUserGroup_01`) and non-numeric user IDs
 * - UserSettingsGeneral\SaveController persisting arbitrary unvalidated theme, lang, and negative resultsPerPage
 */
#[Group('integration')]
final class UserLifecycleDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private array $configOverrides = [];
    private bool $delegatedManager = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configOverrides = [];
        $this->delegatedManager = false;
    }

    #[Test]
    public function userSaveEditPassRejectsMismatchedPasswordsAndPreservesStoredCredential(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readUser = static fn() => $pdo->query('SELECT * FROM User WHERE id = 3')->fetch(PDO::FETCH_ASSOC);
        $before = $readUser();
        self::assertTrue(is_string($before['pass'] ?? null) && $before['pass'] !== '', 'Fixture user must have a stored credential');

        $result = $this->dispatch(
            'post',
            'user/saveEditPass/3',
            [],
            ['password' => 'SyntheticNewPass1!', 'password_repeat' => 'SyntheticDifferentPass2!'],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertTrue(
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR) === [
                'status' => 'ERROR',
                'description' => 'Passwords do not match',
                'data' => null,
            ],
            'The password change must return the mismatch validation error'
        );
        self::assertTrue($before === $readUser(), 'The rejected password change must preserve the stored credential and user row');
    }

    #[Test]
    public function userSaveEditPassPersistsCredentialAndAuditEvent(): void
    {
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => ['edit.']];
        $pdo = getDbHandler()->getConnection();
        $readCredential = static fn() => $pdo->query(
            'SELECT pass, hashSalt, isChangePass, isChangedPass FROM User WHERE id = 3'
        )->fetch(PDO::FETCH_ASSOC);
        $readEvents = static fn() => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.user.pass' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $before = $readCredential();
        $eventsBefore = $readEvents();
        $candidate = 'SyntheticUpdatedPass3!';
        $hashService = new HashServiceAdapter();
        self::assertTrue(is_string($before['pass'] ?? null) && $before['pass'] !== '', 'Fixture user must have a stored credential');
        self::assertFalse($hashService->checkHashKey($candidate, $before['pass']), 'The candidate must differ from the original credential');

        $result = $this->dispatch(
            'post',
            'user/saveEditPass/3',
            [],
            ['password' => $candidate, 'password_repeat' => $candidate],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Password updated', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        $after = $readCredential();
        self::assertTrue(is_string($after['pass'] ?? null) && $hashService->checkHashKey($candidate, $after['pass']), 'The stored hash must verify the new credential');
        self::assertSame('', $after['hashSalt']);
        self::assertSame(0, (int)$after['isChangePass']);
        self::assertSame(1, (int)$after['isChangedPass']);

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('edit.user.pass', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Password updated' . PHP_EOL . 'User: 3', $event['description']);
    }

    #[Test]
    public function userSaveEditRejectsAnotherUsersLogin(): void
    {
        $duplicateLogin = $this->fetchValue('SELECT login FROM User WHERE id = 4');
        self::assertIsString($duplicateLogin);
        $result = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Updated User A',
            'login' => $duplicateLogin,
            'email' => 'user_a@syspass.org',
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ]);

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Duplicated user login/email', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertSame('User A', $this->fetchValue('SELECT name FROM User WHERE id = 3'));
    }

    #[Test]
    public function userSaveEditRenamesWithoutOverwritingCredentials(): void
    {
        $passwordVerifier = $this->fetchValue('SELECT pass FROM User WHERE id = 3');
        $masterPasswordKey = $this->fetchValue('SELECT mKey FROM User WHERE id = 3');
        $email = $this->fetchValue('SELECT email FROM User WHERE id = 3');
        $edit = [
            'name' => 'Updated User A',
            'login' => 'renamed_user_a',
            'email' => $email,
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ];

        $result = $this->dispatch('post', 'user/saveEdit/3', [], $edit);
        $this->assertJsonOk($result, 'User updated');
        self::assertSame('Updated User A', $this->fetchValue('SELECT name FROM User WHERE id = 3'));
        self::assertSame('renamed_user_a', $this->fetchValue('SELECT login FROM User WHERE id = 3'));
        self::assertTrue($passwordVerifier === $this->fetchValue('SELECT pass FROM User WHERE id = 3'));
        self::assertTrue($masterPasswordKey === $this->fetchValue('SELECT mKey FROM User WHERE id = 3'));

        $edit['email'] = $this->fetchValue('SELECT email FROM User WHERE id = 2');
        $duplicate = $this->dispatch('post', 'user/saveEdit/3', [], $edit);
        $body = json_decode($duplicate['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Duplicated user login/email', $body['description']);
        self::assertSame($email, $this->fetchValue('SELECT email FROM User WHERE id = 3'));
    }

    #[Test]
    public function userEditRollsBackUserAndCustomFieldWhenRecoveryIssuanceFails(): void
    {
        $this->configOverrides['isMailEnabled'] = true;
        $pdo = getDbHandler()->getConnection();
        $pdo->exec("INSERT INTO CustomFieldDefinition (id, name, moduleId, typeId, isEncrypted)
            VALUES (20, 'Synthetic note', 701, 1, 0)");
        $pdo->exec("INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (701, 3, 20, 'Before')");
        $pdo->exec("INSERT INTO UserPassRecover (userId, hash, date)
            VALUES (3, 'synthetic-a', UNIX_TIMESTAMP()), (3, 'synthetic-b', UNIX_TIMESTAMP()), (3, 'synthetic-c', UNIX_TIMESTAMP())");
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('send');

        $response = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Changed user',
            'login' => 'user_a',
            'email' => 'user_a@syspass.org',
            'usergroup_id' => '2',
            'userprofile_id' => '1',
            'customfield' => [20 => 'After'],
            'changepass_enabled' => '1',
        ], [MailService::class => $mail]);

        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Attempts exceeded', $body['description']);
        self::assertSame('User A', $this->fetchValue('SELECT name FROM User WHERE id = 3'));
        self::assertSame('Before', $this->fetchValue('SELECT data FROM CustomFieldData WHERE definitionId = 20'));
        self::assertSame(3, (int)$this->fetchValue('SELECT COUNT(*) FROM UserPassRecover WHERE userId = 3'));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function fullUserEditCommitsCustomFieldsAndTokenBeforeSendingMail(bool $mailFails): void
    {
        $this->configOverrides['isMailEnabled'] = true;
        $pdo = getDbHandler()->getConnection();
        $pdo->exec("INSERT INTO CustomFieldDefinition (id, name, moduleId, typeId, isEncrypted)
            VALUES (20, 'Synthetic note', 701, 1, 0), (21, 'Clear this note', 701, 1, 0)");
        $pdo->exec("INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (701, 3, 21, 'Before')");
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('send')->with('Password Change', 'user_a@syspass.org')
            ->willReturnCallback(static function () use ($pdo, $mailFails): void {
                self::assertFalse($pdo->inTransaction());
                self::assertSame('Updated', $pdo->query('SELECT name FROM User WHERE id = 3')->fetchColumn());
                self::assertSame('Saved', $pdo->query('SELECT data FROM CustomFieldData WHERE definitionId = 20')->fetchColumn());
                self::assertFalse($pdo->query('SELECT data FROM CustomFieldData WHERE definitionId = 21')->fetchColumn());
                self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM UserPassRecover WHERE userId = 3')->fetchColumn());
                if ($mailFails) {
                    throw new RuntimeException('Synthetic mail failure');
                }
            });

        $response = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Updated',
            'login' => 'user_a',
            'email' => 'user_a@syspass.org',
            'usergroup_id' => '2',
            'userprofile_id' => '1',
            'customfield' => [20 => 'Saved', 21 => ''],
            'changepass_enabled' => '1',
        ], [MailService::class => $mail]);

        if ($mailFails) {
            $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('WARNING', $body['status']);
            self::assertSame(['committed' => true], $body['data']);
        } else {
            $this->assertJsonOk($response, 'User updated');
        }
    }

    #[Test]
    public function delegatedUserEditPersistsOnlyNameAndNotes(): void
    {
        $this->delegatedManager = true;
        $pdo = getDbHandler()->getConnection();
        $pdo->prepare('UPDATE UserProfile SET profile = :profile WHERE id = (SELECT userProfileId FROM User WHERE id = 4)')
            ->execute(['profile' => Serde::serialize((new ProfileData())->setMgmUsers(true))]);
        $readUser = static fn(): array => $pdo->query('SELECT * FROM User WHERE id = 3')->fetch(\PDO::FETCH_ASSOC);
        $before = $readUser();

        $edit = ['name' => 'Updated ordinary name', 'notes' => 'Updated ordinary notes'];
        $denied = $this->dispatch('post', 'user/saveEdit/3', [], $edit + [
            'login' => $before['login'],
            'email' => $before['email'],
            'usergroup_id' => $before['userGroupId'],
            'userprofile_id' => $before['userProfileId'],
            'adminapp_enabled' => '1',
        ]);
        $response = json_decode($denied['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $response['status']);
        self::assertSame('Only application administrators can change account security fields', $response['description']);
        self::assertTrue($before === $readUser(), 'Rejected edit changed the stored row');

        $editView = $this->dispatch('get', 'user/edit/3');
        $view = json_decode($editView['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $view['status']);
        $html = $view['data']['html'];
        self::assertStringContainsString('name="name"', $html);
        self::assertStringContainsString('name="notes"', $html);
        self::assertStringNotContainsString('name="email"', $html);
        self::assertStringNotContainsString('name="userprofile_id"', $html);
        self::assertStringNotContainsString('name="isLdap"', $html);

        $allowed = $this->dispatch('post', 'user/saveEdit/3', [], $edit);
        $this->assertJsonOk($allowed, 'User updated');
        $after = $readUser();
        self::assertSame($edit, array_intersect_key($after, $edit));
        $untouched = $edit + ['lastUpdate' => null];
        self::assertTrue(
            array_diff_key($before, $untouched) === array_diff_key($after, $untouched),
            'Ordinary edit changed fields outside name, notes, and the update timestamp',
        );
    }

    #[Test]
    public function protectedDemoUserEditLeavesTheRowUnchanged(): void
    {
        $this->configOverrides = ['isDemoEnabled' => true];

        $demoResult = $this->dispatch('post', 'user/saveEdit/2', [], [
            'name' => 'Demo Edited',
            'login' => 'renamed_demo',
            'email' => 'demo@syspass.org',
            'userprofile_id' => 2,
            'usergroup_id' => 2,
        ]);

        self::assertSame(200, $demoResult['code']);
        $demoJson = json_decode($demoResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $demoJson['status']);
        self::assertSame('Ey, this is a DEMO!!', $demoJson['description']);
        self::assertSame('sysPass demo', $this->fetchValue('SELECT name FROM User WHERE id = 2'));
        self::assertSame('demo', $this->fetchValue('SELECT login FROM User WHERE id = 2'));
    }

    #[Test]
    public function userSaveEditRejectsMissingNameAndPreservesUserAndCustomFields(): void
    {
        $pdo = getDbHandler()->getConnection();
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic edit field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::USER]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        $field->execute([AclActionsInterface::USER, 3, $definitionId, 'Before rejected edit']);

        $readUser = static fn() => $pdo->query('SELECT * FROM User WHERE id = 3')->fetch(PDO::FETCH_ASSOC);
        $readCustomFields = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $userBefore = $readUser();
        $customFieldsBefore = $readCustomFields();
        self::assertIsArray($userBefore, 'The fixture user must exist');

        $result = $this->dispatch(
            'post',
            'user/saveEdit/3',
            [],
            [
                'login' => 'rejected_edit',
                'email' => 'rejected-edit@example.test',
                'usergroup_id' => '2',
                'userprofile_id' => '2',
                'notes' => 'Rejected user notes',
                'customfield' => [$definitionId => 'Rejected custom field value'],
            ],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'An username is needed', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertTrue($userBefore === $readUser(), 'The rejected edit must preserve the complete user row');
        self::assertTrue($customFieldsBefore === $readCustomFields(), 'The rejected edit must preserve all custom-field rows');
    }

    #[Test]
    public function userSaveEditPersistsUserAndAuditEvent(): void
    {
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => ['edit.']];
        $pdo = getDbHandler()->getConnection();
        $readUser = static fn() => $pdo->query('SELECT * FROM User WHERE id = 3')->fetch(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.user' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $userBefore = $readUser();
        $eventsBefore = $readEvents();
        self::assertIsArray($userBefore);

        $updated = ['name' => 'Updated User A', 'notes' => 'Updated synthetic notes'];
        $result = $this->dispatch(
            'post',
            'user/saveEdit/3',
            [],
            $updated + ['login' => 'user_a', 'email' => $userBefore['email'], 'userprofile_id' => '1', 'usergroup_id' => '2'],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'User updated', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        $userAfter = $readUser();
        self::assertSame($updated, array_intersect_key($userAfter, $updated));
        $otherFields = array_diff_key($userBefore, $updated, ['lastUpdate' => null]);
        self::assertTrue($otherFields === array_intersect_key($userAfter, $otherFields), 'Unedited fields must remain unchanged');

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('edit.user', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('User updated' . PHP_EOL . 'User: Updated User A', $event['description']);
    }

    #[Test]
    public function userSaveEditLimitsDelegatedManagersToOrdinaryMetadata(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readUser = static fn(int $id) => $pdo->query('SELECT * FROM User WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare('UPDATE UserProfile SET profile = :profile WHERE id = (SELECT userProfileId FROM User WHERE id = 4)')
            ->execute(['profile' => Serde::serialize((new ProfileData())->setMgmUsers(true))]);
        $userBefore = $readUser(3);
        $adminBefore = $readUser(1);
        $csrf = 'v2.synthetic-delegated-edit-token';
        $headers = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $csrf];
        $session = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getCSRF' => $csrf,
            'getUserData' => $this->getUserDataDto()->mutate(['id' => 4, 'isAdminApp' => false, 'isAdminAcc' => false]),
            'getUserProfile' => (new ProfileData())->setMgmUsers(true),
        ]);
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            Context::class => $session,
            SessionContext::class => $session,
        ];
        $details = ['name' => 'Delegated display name', 'notes' => 'Delegated notes'];
        $fields = $details + [
            'login' => $userBefore['login'],
            'email' => $userBefore['email'],
            'usergroup_id' => $userBefore['userGroupId'],
            'userprofile_id' => $userBefore['userProfileId'],
        ];
        foreach ([
            [3, ['userprofile_id' => $userBefore['userProfileId'] === 2 ? 3 : 2] + $fields],
            [3, ['email' => 'different@example.test'] + $fields],
            [1, $details],
        ] as [$id, $rejectedFields]) {
            $rejected = $this->dispatch('post', 'user/saveEdit/' . $id, [], $rejectedFields, $overrides, $headers);
            self::assertSame(200, $rejected['code'], $rejected['body']);
            self::assertSame('ERROR', json_decode($rejected['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
        self::assertTrue($userBefore === $readUser(3), 'Denied edits must preserve the ordinary user');
        self::assertTrue($adminBefore === $readUser(1), 'Denied edits must preserve the administrator');

        $saved = $this->dispatch('post', 'user/saveEdit/3', [], $details, $overrides, $headers);
        self::assertSame(200, $saved['code'], $saved['body']);
        $this->assertJsonOk($saved, 'User updated');
        $userAfter = $readUser(3);
        self::assertSame($fields['name'], $userAfter['name']);
        self::assertSame($fields['notes'], $userAfter['notes']);
        $otherFields = array_diff_key($userBefore, ['name' => null, 'notes' => null, 'lastUpdate' => null]);
        self::assertTrue($otherFields === array_intersect_key($userAfter, $otherFields), 'Delegated edits must preserve all other fields');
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
        $this->assertGetDeletionContract(
            $pdo,
            'user',
            'User',
            AclActionsInterface::USER,
            $this->seedUserDeletionTargets($pdo),
            2,
            'fk_Notification_userId',
            ['User' => 'id', 'ItemPreset' => 'userId', 'UserToUserGroup' => 'userId']
        );
    }

    #[Test]
    public function userGroupDeleteGetEnforcesAccessPreservesRejectedGroupsAndAuditsSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$ids, $referencedId] = $this->seedGroupOrProfileDeletionTargets($pdo, 'UserGroup', 'userGroupId', AclActionsInterface::GROUP);
        $this->assertGetDeletionContract(
            $pdo,
            'userGroup',
            'Group',
            AclActionsInterface::GROUP,
            $ids,
            $referencedId,
            'fk_User_userGroupId',
            ['UserGroup' => 'id', 'ItemPreset' => 'userGroupId', 'UserToUserGroup' => 'userGroupId', 'AccountToUserGroup' => 'userGroupId']
        );
    }

    #[Test]
    public function userProfileDeleteGetEnforcesAccessPreservesRejectedProfilesAndAuditsSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$ids, $referencedId] = $this->seedGroupOrProfileDeletionTargets($pdo, 'UserProfile', 'userProfileId', AclActionsInterface::PROFILE);
        $this->assertGetDeletionContract(
            $pdo,
            'userProfile',
            'Profile',
            AclActionsInterface::PROFILE,
            $ids,
            $referencedId,
            'fk_User_userProfileId',
            ['UserProfile' => 'id', 'ItemPreset' => 'userProfileId']
        );
    }

    #[Test]
    public function userProfileSaveEditEnforcesAccessPreservesRejectedStateAndAuditsSuccess(): void
    {
        $this->assertProfileSaveContract(3);
    }

    #[Test]
    public function userProfileSaveCreateEnforcesAccessPreservesRejectedStateAndAuditsSuccess(): void
    {
        $this->assertProfileSaveContract(null);
    }

    private function assertProfileSaveContract(?int $profileId): void
    {
        $action = $profileId === null ? 'create.userProfile' : 'edit.userProfile';
        $message = $profileId === null ? 'Profile added' : 'Profile updated';
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => [$action]];
        $pdo = getDbHandler()->getConnection();
        $moduleId = AclActionsInterface::PROFILE;
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic profile field', ?, 1, 0)"
        );
        $definition->execute([$moduleId]);
        $definitionId = (int)$pdo->lastInsertId();
        if ($profileId !== null) {
            $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
            $field->execute([$moduleId, $profileId, $definitionId, 'Original profile field']);
        }

        $events = $pdo->prepare(
            'SELECT id, action, userId, login, level, description FROM EventLog WHERE action = ? ORDER BY id'
        );
        $readEvents = static function () use ($events, $action): array {
            $events->execute([$action]);
            return $events->fetchAll(PDO::FETCH_ASSOC);
        };
        $readState = static fn(): array => [
            'profiles' => $pdo->query('SELECT id, name, profile FROM UserProfile ORDER BY id')
                ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC),
            'assignments' => $pdo->query('SELECT id, userProfileId FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'fields' => $pdo->query(
                'SELECT itemId, definitionId, data FROM CustomFieldData WHERE moduleId = ' . $moduleId . ' ORDER BY itemId, definitionId'
            )->fetchAll(PDO::FETCH_ASSOC),
            'events' => $readEvents(),
        ];
        $before = $readState();
        if ($profileId !== null) {
            self::assertSame('Usuarios', $before['profiles'][$profileId]['name']);
        }

        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $admin = $this->getUserDataDto();
        $active = [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getCSRF' => $csrf,
            'getUserData' => $admin,
            'getUserProfile' => new ProfileData(),
        ];
        $authorized = self::createConfiguredStub(SessionContext::class, $active);
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $headers = $ajax + ['HTTP_X_CSRF' => $csrf];
        $sessionError = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $tokenError = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];
        $denied = ['status' => 'ERROR', 'description' => "You don't have permission to do this operation", 'data' => null];
        $route = $profileId === null ? 'userProfile/saveCreate' : 'userProfile/saveEdit/' . $profileId;
        $name = $profileId === null ? 'Synthetic Created Profile' : 'Synthetic Updated Profile';
        $fieldValue = 'Saved profile field';
        $post = [
            'profile_name' => $name,
            'profile_accview' => 'on',
            'profile_tags' => 'on',
            'customfield' => [$definitionId => $fieldValue],
        ];

        $unprivileged = self::createConfiguredStub(SessionContext::class, array_replace($active, [
            'getUserData' => $admin->mutate(['id' => 3, 'login' => 'user_a', 'isAdminApp' => false, 'isAdminAcc' => false]),
        ]));
        foreach ([
            'anonymous' => [self::createConfiguredStub(SessionContext::class, ['getUserData' => new UserDto()]), $headers, 200, $sessionError],
            'incomplete authentication' => [
                self::createConfiguredStub(SessionContext::class, ['getAuthCompleted' => false] + $active), $headers, 200, $sessionError,
            ],
            'missing profile management permission' => [$unprivileged, $headers, 200, $denied],
            'missing CSRF' => [$authorized, $ajax, 500, $tokenError],
            'invalid CSRF' => [$authorized, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $tokenError],
        ] as $case => [$context, $requestHeaders, $code, $expected]) {
            $result = $this->dispatch('post', $route, [], $post, $overrides + [Context::class => $context], $requestHeaders);
            self::assertSame($code, $result['code'], $case);
            self::assertSame($expected, $this->decodeJson($result['body']), $case);
            self::assertSame($before, $readState(), $case);
        }

        $overrides[Context::class] = $authorized;
        $rejected = $this->dispatch('post', $route, [], ['profile_name' => 'admin'] + $post, $overrides, $headers);
        self::assertSame(200, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Duplicated profile name', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($before, $readState());

        $response = new Response();
        $saved = $this->dispatch('post', $route, [], $post, $overrides + [Response::class => $response], $headers);
        self::assertSame(200, $saved['code']);
        self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'));
        self::assertSame(['status' => 'OK', 'description' => $message, 'data' => null], $this->decodeJson($saved['body']));

        $after = $readState();
        $expectedFields = [];
        if ($profileId === null) {
            $newProfiles = array_diff_key($after['profiles'], $before['profiles']);
            self::assertCount(1, $newProfiles);
            $profileId = array_key_first($newProfiles);
            $expectedFields = $before['fields'];
        } else {
            unset($before['profiles'][$profileId]);
        }
        $profile = $after['profiles'][$profileId];
        self::assertSame($name, $profile['name']);
        self::assertEquals(
            (new ProfileData())->setAccView(true)->setMgmTags(true),
            Serde::deserialize($profile['profile'], ProfileData::class)
        );
        unset($after['profiles'][$profileId]);
        self::assertSame($before['profiles'], $after['profiles']);
        self::assertSame($before['assignments'], $after['assignments']);
        $expectedFields[] = ['itemId' => $profileId, 'definitionId' => $definitionId, 'data' => $fieldValue];
        self::assertSame($expectedFields, $after['fields']);
        self::assertCount(count($before['events']) + 1, $after['events']);
        $event = array_pop($after['events']);
        self::assertSame($before['events'], $after['events']);
        self::assertSame($action, $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame(implode(PHP_EOL, [$message, 'Name: ' . $name]), $event['description']);
    }

    /**
     * @param list<int> $ids
     * @param array<string, string> $cascadeColumns
     */
    private function assertGetDeletionContract(
        PDO $pdo,
        string $resource,
        string $label,
        int $moduleId,
        array $ids,
        int $referencedId,
        string $constraint,
        array $cascadeColumns
    ): void {
        $rowAction = 'delete.' . $resource;
        $selectionAction = $rowAction . '.selection';
        $this->configOverrides = [
            'isLogEnabled' => true,
            'getLogEvents' => [$rowAction, $selectionAction],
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

        [$rowId, $firstBatchId, $secondBatchId] = $ids;
        $readState = static fn() => [
            'User' => $pdo->query('SELECT * FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'UserGroup' => $pdo->query('SELECT * FROM UserGroup ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'UserProfile' => $pdo->query('SELECT * FROM UserProfile ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'AccountToUserGroup' => $pdo->query('SELECT * FROM AccountToUserGroup ORDER BY accountId, userGroupId')->fetchAll(PDO::FETCH_ASSOC),
            'ItemPreset' => $pdo->query('SELECT * FROM ItemPreset ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'UserToUserGroup' => $pdo->query('SELECT * FROM UserToUserGroup ORDER BY userId, userGroupId')->fetchAll(PDO::FETCH_ASSOC),
            'CustomFieldData' => $pdo->query('SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId')->fetchAll(PDO::FETCH_ASSOC),
            'Notification' => $pdo->query('SELECT * FROM Notification ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $auditQuery = $pdo->prepare(
            'SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN (?, ?) ORDER BY id'
        );
        $readAudit = static function () use ($auditQuery, $rowAction, $selectionAction): array {
            $auditQuery->execute([$rowAction, $selectionAction]);
            return $auditQuery->fetchAll(PDO::FETCH_ASSOC);
        };
        $stateBefore = $readState();
        $auditBefore = $readAudit();
        $jsonRequest = ['HTTP_ACCEPT' => 'application/json'];
        $routes = [
            [$resource . '/delete/' . $rowId, []],
            [$resource . '/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ];

        foreach ($routes as [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $unprivileged], $jsonRequest);
            $this->assertDeletionResponse($result, 'ERROR', "You don't have permission to do this operation");
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'ACL denial must preserve user state and deletion events');

            foreach ([$anonymous, $incomplete] as $context) {
                $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                $this->assertDeletionResponse($result, 10, 'Session not started or timed out', []);
                self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Session rejection must preserve user state and deletion events');
            }
        }

        foreach ([
            [$resource . '/delete/' . $referencedId, []],
            [$resource . '/delete', ['items' => [$firstBatchId, $referencedId]]],
        ] as [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $json = json_decode($result['body'], true);
            self::assertSame(200, $result['code']);
            self::assertTrue(
                ($json['status'] ?? null) === 'ERROR'
                    && ($json['description'] ?? null) === 'Integrity constraint'
                    && is_string($json['data'] ?? null) && str_contains($json['data'], $constraint),
                'GET deletion of a referenced row must report the expected integrity constraint'
            );
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Foreign-key rejection must preserve the selection, its dependents and deletion events');
        }

        $rowMessage = $label . ' deleted';
        $selectionMessage = $label . 's deleted';
        $deletions = [
            [$routes[0], [$rowId], $rowAction, $rowMessage, $rowMessage . PHP_EOL . $label . ': ' . $rowId],
            [$routes[1], [$firstBatchId, $secondBatchId], $selectionAction, $selectionMessage, $selectionMessage],
        ];
        foreach ($deletions as [[$route, $query], $deletedIds, $action, $message, $description]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $this->assertDeletionResponse($result, 'OK', $message);
            foreach ($cascadeColumns as $table => $column) {
                $stateBefore[$table] = array_values(array_filter(
                    $stateBefore[$table],
                    static fn(array $row): bool => !in_array((int)$row[$column], $deletedIds, true)
                ));
            }
            $stateBefore['CustomFieldData'] = array_values(array_filter(
                $stateBefore['CustomFieldData'],
                static fn(array $row): bool => (int)$row['moduleId'] !== $moduleId
                    || !in_array((int)$row['itemId'], $deletedIds, true)
            ));
            self::assertTrue($stateBefore === $readState(), 'GET success must remove only the requested rows and their dependents');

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

    /** @return array{list<int>, int} */
    private function seedGroupOrProfileDeletionTargets(PDO $pdo, string $table, string $foreignKey, int $moduleId): array
    {
        $isGroup = $moduleId === AclActionsInterface::GROUP;
        $insert = $pdo->prepare($isGroup
            ? 'INSERT INTO UserGroup (name, description) VALUES (?, ?)'
            : 'INSERT INTO UserProfile (name, profile) VALUES (?, ?)');
        $details = $isGroup ? 'Synthetic group' : serialize(new ProfileData());
        $preset = $pdo->prepare("INSERT INTO ItemPreset (type, $foreignKey, hash) VALUES ('sessionTimeout', ?, ?)");
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic deletion field', ?, 1, 0)"
        );
        $definition->execute([$moduleId]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        $membership = $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (3, ?)');
        $grant = $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (1, ?, 0)');

        $ids = [];
        foreach (['row', 'batch_a', 'batch_b', 'referenced'] as $label) {
            $insert->execute(['Synthetic ' . $table . ' ' . $label, $details]);
            $id = (int)$pdo->lastInsertId();
            $ids[] = $id;
            $preset->execute([$id, 'synthetic-' . $table . '-' . $label]);
            $field->execute([$moduleId, $id, $definitionId, 'synthetic-field']);
            if ($isGroup) {
                $membership->execute([$id]);
                $grant->execute([$id]);
            }
        }

        $referencedId = array_pop($ids);
        $reference = $pdo->prepare("UPDATE User SET $foreignKey = ? WHERE id = 4");
        $reference->execute([$referencedId]);
        return [$ids, $referencedId];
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

    private function assertDeletionResponse(array $result, string|int $status, string $description, ?array $data = null): void
    {
        self::assertSame(200, $result['code']);
        $expected = ['status' => $status, 'description' => $description, 'data' => $data];
        if ($status === 10) {
            $expected['messages'] = [];
        }
        self::assertTrue(json_decode($result['body'], true) === $expected, 'GET deletion must return the expected response envelope');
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
        $readGroups = static fn(): array => $pdo->query('SELECT * FROM UserGroup ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readMemberships = static fn(): array => $pdo->query(
            'SELECT * FROM UserToUserGroup ORDER BY userId, userGroupId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $groupsBefore = $readGroups();
        $membershipsBefore = $readMemberships();
        $acl = [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))];
        $headers = ['HTTP_ACCEPT' => 'application/json'];

        $dupResult = $this->dispatch('post', 'userGroup/saveCreate', [], [
            'name' => 'Dup Members Group',
            'description' => 'Synthetic group with duplicate members',
            'users' => ['1', '1'],
        ], $acl, $headers);

        self::assertSame(200, $dupResult['code']);
        $dupJson = json_decode($dupResult['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Integrity constraint'],
            array_diff_key($dupJson, ['data' => null])
        );
        self::assertIsString($dupJson['data'] ?? null);
        self::assertMatchesRegularExpression(
            '/^SQLSTATE\[23000\].*Duplicate entry.*\buk_UserToUserGroup_01\b/',
            $dupJson['data']
        );
        self::assertSame($groupsBefore, $readGroups());
        self::assertSame($membershipsBefore, $readMemberships());

        $typeErrResult = $this->dispatch('post', 'userGroup/saveCreate', [], [
            'name' => 'String User Group',
            'description' => 'Non-numeric user id triggers TypeError in strict UserToUserGroup::add, wrapped in Rollback',
            'users' => ['abc'],
        ], $acl, $headers);

        self::assertSame(200, $typeErrResult['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Rollback', 'data' => null],
            json_decode($typeErrResult['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertSame($groupsBefore, $readGroups());
        self::assertSame($membershipsBefore, $readMemberships());
    }

    #[Test]
    public function userSettingsGeneralPersistsArbitraryUnvalidatedThemeLangAndNegativeResultsPerPage(): void
    {
        $context = $this->getContext();
        $before = $this->readUserRows();
        self::assertArrayHasKey(1, $before);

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

        $after = $this->readUserRows();
        self::assertArrayHasKey(1, $after);
        $blob = (string)$after[1]['preferences'];
        self::assertTrue($before[1]['preferences'] !== $blob, 'The fixture preferences must change');
        $prefs = json_decode($blob, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('../../nonexistent-theme', $prefs['theme']);
        self::assertSame('xx_INVALID', $prefs['lang']);
        self::assertSame(-5, $prefs['resultsPerPage']);

        $before[1]['preferences'] = $blob;
        self::assertTrue($before === $after, 'Only the current user’s preferences may change');
    }

    #[Test]
    public function userSettingsGeneralRejectsIncompleteSessionAndPreservesUserRows(): void
    {
        $before = $this->readUserRows();
        self::assertArrayHasKey(1, $before);

        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(false);
        $context->method('getUserData')->willReturn($this->getUserDataDto());

        $result = $this->dispatch(
            'post',
            'userSettingsGeneral/save',
            [],
            ['resultsperpage' => 37, 'account_link' => 'on'],
            [Context::class => $context, SessionContext::class => $context],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertTrue($before === $this->readUserRows(), 'A rejected save must preserve all user rows');
    }

    private function readUserRows(): array
    {
        return getDbHandler()->getConnection()
            ->query('SELECT id, User.* FROM User ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    #[Test]
    public function userSaveCreatePersistsUserAndAuditEvent(): void
    {
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => ['create.']];
        $pdo = getDbHandler()->getConnection();
        $userQuery = $pdo->prepare(
            'SELECT id, name, login, email, notes, userGroupId, userProfileId, pass, isAdminApp, isAdminAcc FROM User WHERE login = ?'
        );
        $login = 'synthetic_create_user';
        $readUser = static function () use ($userQuery, $login): array {
            $userQuery->execute([$login]);
            return $userQuery->fetchAll(PDO::FETCH_ASSOC);
        };
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.user' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([], $readUser());
        $eventsBefore = $readEvents();

        $name = 'Synthetic Created User';
        $email = 'synthetic-create@example.test';
        $notes = 'Notes for the synthetic user';
        $password = 'SyntheticCreatedPass1!';
        $result = $this->dispatch(
            'post',
            'user/saveCreate',
            [],
            [
                'name' => $name,
                'login' => $login,
                'email' => $email,
                'notes' => $notes,
                'usergroup_id' => '2',
                'userprofile_id' => '2',
                'password' => $password,
                'password_repeat' => $password,
            ],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'User added', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        $users = $readUser();
        self::assertCount(1, $users);
        $user = $users[0];
        self::assertGreaterThan(0, (int)$user['id']);
        self::assertSame($name, $user['name']);
        self::assertSame($login, $user['login']);
        self::assertSame($email, $user['email']);
        self::assertSame($notes, $user['notes']);
        self::assertSame(2, (int)$user['userGroupId']);
        self::assertSame(2, (int)$user['userProfileId']);
        self::assertSame(0, (int)$user['isAdminApp']);
        self::assertSame(0, (int)$user['isAdminAcc']);
        self::assertTrue(
            is_string($user['pass']) && (new HashServiceAdapter())->checkHashKey($password, $user['pass']),
            'The stored credential hash must verify the submitted synthetic password'
        );

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('create.user', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('User added' . PHP_EOL . 'User: ' . $name, $event['description']);
    }

    #[Test]
    public function userSaveCreateRejectsDuplicateLoginAndPreservesUsersAndAuditLog(): void
    {
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => ['create.']];
        $pdo = getDbHandler()->getConnection();
        $readUsers = static fn(): array => $pdo->query('SELECT * FROM User ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query('SELECT * FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $usersBefore = $readUsers();
        $eventsBefore = $readEvents();
        $email = 'duplicate-login-attempt@example.test';
        self::assertContains('user_a', array_column($usersBefore, 'login'));
        self::assertNotContains($email, array_column($usersBefore, 'email'));

        $password = 'SyntheticDuplicatePass1!';
        $result = $this->dispatch(
            'post',
            'user/saveCreate',
            [],
            [
                'name' => 'Synthetic Duplicate User',
                'login' => 'USER_A',
                'email' => $email,
                'usergroup_id' => '2',
                'userprofile_id' => '2',
                'password' => $password,
                'password_repeat' => $password,
            ],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Duplicated user login/email', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertTrue($usersBefore === $readUsers(), 'Duplicate login rejection must preserve all user rows');
        self::assertTrue($eventsBefore === $readEvents(), 'Duplicate login rejection must preserve the audit log');
    }

    #[Test]
    public function userGroupSaveCreatePersistsGroupMembershipsAndAuditEvent(): void
    {
        $this->configOverrides = ['isLogEnabled' => true, 'getLogEvents' => ['create.']];
        $pdo = getDbHandler()->getConnection();
        $readGroups = static fn(): array => $pdo->query('SELECT * FROM UserGroup ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readMemberships = static fn(): array => $pdo->query(
            'SELECT userGroupId, userId FROM UserToUserGroup ORDER BY userGroupId, userId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.userGroup' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $groupsBefore = $readGroups();
        $membershipsBefore = $readMemberships();
        $eventsBefore = $readEvents();

        $name = 'Synthetic Created Group';
        $description = 'Description for the synthetic group';
        $result = $this->dispatch(
            'post',
            'userGroup/saveCreate',
            [],
            ['name' => $name, 'description' => $description, 'users' => ['1', '3']],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Group added', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        $groupsAfter = $readGroups();
        self::assertCount(count($groupsBefore) + 1, $groupsAfter);
        $group = array_pop($groupsAfter);
        self::assertSame($groupsBefore, $groupsAfter);
        self::assertSame($name, $group['name']);
        self::assertSame($description, $group['description']);
        $groupId = (int)$group['id'];
        self::assertGreaterThan(0, $groupId);

        $membershipsAfter = $readMemberships();
        self::assertCount(count($membershipsBefore) + 2, $membershipsAfter);
        self::assertSame($membershipsBefore, array_slice($membershipsAfter, 0, count($membershipsBefore)));
        $newMemberships = array_slice($membershipsAfter, count($membershipsBefore));
        self::assertSame([$groupId, $groupId], array_map('intval', array_column($newMemberships, 'userGroupId')));
        self::assertSame([1, 3], array_map('intval', array_column($newMemberships, 'userId')));

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        $event = array_pop($eventsAfter);
        self::assertSame($eventsBefore, $eventsAfter);
        self::assertSame('create.userGroup', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Group added' . PHP_EOL . 'Name: ' . $name, $event['description']);
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->configOverrides);
    }

    protected function getUserDataDto(): UserDto
    {
        $actor = parent::getUserDataDto();

        return $this->delegatedManager ? $actor->mutate(['id' => 4, 'isAdminApp' => false]) : $actor;
    }
}
