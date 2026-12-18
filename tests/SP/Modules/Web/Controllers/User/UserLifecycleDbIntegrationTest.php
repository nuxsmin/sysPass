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

use DOMDocument;
use DOMXPath;
use Error;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;

use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP characterization tests for User, UserGroup, UserProfile, and UserSettingsGeneral:
 * - User profile edits preserving credentials and checking duplicate identities
 * - Demo-mode rejection of edits to the protected demo user
 * - User\DeleteController and UserProfile\DeleteController cascades on UserToUserGroup & ItemPreset
 * - Read-only Group and Profile views, including Profile permission values and usage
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
    public function disablingAUserRevokesOnlyTheirWebSessionGeneration(): void
    {
        $pdo = getDbHandler()->getConnection();
        $readGeneration = static function (int $id) use ($pdo): string|false {
            $query = $pdo->prepare('SELECT generation FROM TotpWebSessionGeneration WHERE userId = ?');
            $query->execute([$id]);

            return $query->fetchColumn();
        };
        $otherGeneration = $readGeneration(1);
        $previousGeneration = $readGeneration(3);
        $edit = [
            'name' => 'User A',
            'login' => 'user_a',
            'email' => $this->fetchValue('SELECT email FROM User WHERE id = 3'),
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ];

        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $edit + ['disabled' => '1']));
        self::assertSame(1, (int) $this->fetchValue('SELECT isDisabled FROM User WHERE id = 3'));
        $revokedGeneration = $readGeneration(3);
        self::assertIsString($revokedGeneration);
        self::assertNotSame($previousGeneration, $revokedGeneration);
        self::assertSame($otherGeneration, $readGeneration(1));

        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $edit + ['disabled' => '1']));
        self::assertSame($revokedGeneration, $readGeneration(3));
        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $edit));
        self::assertSame(0, (int) $this->fetchValue('SELECT isDisabled FROM User WHERE id = 3'));
        $reenabledGeneration = $readGeneration(3);
        self::assertIsString($reenabledGeneration);
        self::assertNotSame($revokedGeneration, $reenabledGeneration);
        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $edit));
        self::assertSame($reenabledGeneration, $readGeneration(3));
    }

    #[Test]
    public function failedDisableRollsBackTheWebSessionGeneration(): void
    {
        $pdo = getDbHandler()->getConnection();
        $generation = str_repeat('a', 32);
        $pdo->prepare('INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (3, ?)')->execute([$generation]);
        $customFields = $this->createMock(CustomFieldDataService::class);
        $customFields->expects(self::once())->method('saveValuesForItem')
            ->willThrowException(SPException::error('Synthetic edit failure'));

        $result = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'User A',
            'login' => 'user_a',
            'email' => $this->fetchValue('SELECT email FROM User WHERE id = 3'),
            'userprofile_id' => 1,
            'usergroup_id' => 2,
            'disabled' => '1',
        ], [CustomFieldDataService::class => $customFields]);

        $body = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Synthetic edit failure', $body['description']);
        self::assertSame(0, (int) $this->fetchValue('SELECT isDisabled FROM User WHERE id = 3'));
        self::assertSame($generation, $this->fetchValue('SELECT generation FROM TotpWebSessionGeneration WHERE userId = 3'));
    }

    #[Test]
    public function userEditRollsBackUserAndCustomFieldWhenRecoveryIssuanceFails(): void
    {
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
        $generation = $this->fetchValue('SELECT generation FROM TotpWebSessionGeneration WHERE userId = 3');

        $edit = ['name' => 'Updated ordinary name', 'notes' => 'Updated ordinary notes'];
        $denied = $this->dispatch('post', 'user/saveEdit/3', [], $edit + [
            'login' => $before['login'],
            'email' => $before['email'],
            'usergroup_id' => $before['userGroupId'],
            'userprofile_id' => $before['userProfileId'],
            'adminapp_enabled' => '1',
            'disabled' => '1',
        ]);
        $response = json_decode($denied['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $response['status']);
        self::assertSame('Only application administrators can change account security fields', $response['description']);
        self::assertTrue($before === $readUser(), 'Rejected edit changed the stored row');
        self::assertSame($generation, $this->fetchValue('SELECT generation FROM TotpWebSessionGeneration WHERE userId = 3'));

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
    public function groupAndProfileViewsRenderReadOnlyFieldsAndProfileUsage(): void
    {
        $groupView = $this->dispatch('get', 'userGroup/view/1');
        $groupJson = $this->assertJsonOk($groupView);
        $groupHtml = $groupJson['data']['html'] ?? '';

        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($groupHtml, LIBXML_NOERROR | LIBXML_NOWARNING));
        $groupFields = new DOMXPath($document);
        self::assertSame('Admins', $groupFields->evaluate('string(//input[@name="name"][@readonly]/@value)'));
        self::assertSame(
            'sysPass Admins',
            $groupFields->evaluate('string(//input[@name="description"][@readonly]/@value)')
        );

        $profileView = $this->dispatch('get', 'userProfile/view/1');
        $profileJson = $this->assertJsonOk($profileView);
        $profileHtml = $profileJson['data']['html'] ?? '';

        self::assertTrue($document->loadHTML($profileHtml, LIBXML_NOERROR | LIBXML_NOWARNING));
        $profileFields = new DOMXPath($document);
        self::assertSame('Admin', $profileFields->evaluate('string(//input[@name="profile_name"][@readonly]/@value)'));
        self::assertSame(0.0, $profileFields->evaluate('count(//input[@type="checkbox"])'));
        self::assertGreaterThan(
            0,
            $profileFields->evaluate(
                'count(//span[@class="sp-readonly-value"][normalize-space()="Yes" or normalize-space()="No"])'
            )
        );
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

    protected function getUserDataDto(): UserDto
    {
        $actor = parent::getUserDataDto();

        return $this->delegatedManager ? $actor->mutate(['id' => 4, 'isAdminApp' => false]) : $actor;
    }
}
