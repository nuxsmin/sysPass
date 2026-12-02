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

namespace SP\Tests\Modules\Web\Controllers\UserGroup;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Account\Dtos\AccountHistoryCreateDto;
use SP\Domain\Account\Models\Account;
use SP\Domain\Account\Ports\AccountHistoryRepository;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Domain\Account\Ports\AccountToUserGroupRepository;
use SP\Domain\Account\Ports\AccountToUserRepository;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\ServiceException;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\CustomField\Models\CustomFieldData;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserGroupRepository;
use SP\Domain\User\Ports\UserPassRecoverService;
use SP\Domain\User\Ports\UserProfileRepository;
use SP\Domain\User\Ports\UserRepository;
use SP\Domain\User\Ports\UserToUserGroupRepository;
use SP\Tests\DatabaseIntegrationTestCase;

use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for the user group area.
 */
#[Group('integration')]
final class UserGroupDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';
    private const DELETION_FIXTURE_DESCRIPTION = 'Synthetic group description';

    private \Psr\Container\ContainerInterface $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = $this->buildContainer(self::buildRequest('get', 'index.php'));
    }

    private function setProfile(int $id, ProfileData $profile): void
    {
        $profiles = $this->fixtures->get(UserProfileRepository::class);
        $profiles->update($profiles->getById($id)->getData(UserProfile::class)->dehydrate($profile));
    }

    private function setOrdinaryFixtureUser(int $id, ?int $profileId, ?int $groupId, bool $accountAdmin = false): void
    {
        $users = $this->fixtures->get(UserRepository::class);
        $user = $users->getById($id)->getData(User::class);
        $users->update($user->mutate([
            'userProfileId' => $profileId ?? $user->getUserProfileId(),
            'userGroupId' => $groupId ?? $user->getUserGroupId(),
            'isAdminApp' => false, 'isAdminAcc' => $accountAdmin, 'isDisabled' => false,
        ]));
    }

    private static function probeLock(\PDO $connection, \PDOStatement $statement, int $groupId): ?int
    {
        $connection->beginTransaction();
        try {
            $statement->execute([$groupId]);
            return null;
        } catch (\PDOException $exception) {
            return (int)($exception->errorInfo[1] ?? 0);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param non-empty-list<string> $names
     * @return array{
     *     session: SessionContext,
     *     groupNames: array<int, string>,
     *     expectedFields: list<array{moduleId: int, itemId: int, definitionId: int, data: string, key: null}>
     * }
     */
    private function createDelegatedDeletionFixture(array $names): array
    {
        $profile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $profile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 2, 2);
        $groups = $this->fixtures->get(UserGroupRepository::class);
        $memberships = $this->fixtures->get(UserToUserGroupRepository::class);
        $fields = $this->fixtures->get(CustomFieldDataService::class);
        $groupNames = [];
        $expectedFields = [];
        foreach ($names as $name) {
            $group = new UserGroup(['name' => $name, 'description' => self::DELETION_FIXTURE_DESCRIPTION]);
            $id = $groups->create($group)->getLastId();
            $groupNames[$id] = $name;
            $memberships->add($id, [3]);
            $field = [
                'moduleId' => AclActionsInterface::GROUP, 'itemId' => $id, 'definitionId' => 2, 'data' => $name, 'key' => null,
            ];
            $fields->create(new CustomFieldData($field));
            $expectedFields[] = $field;
        }

        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($profile);
        $session->method('getCSRF')->willReturn(null);

        return ['session' => $session, 'groupNames' => $groupNames, 'expectedFields' => $expectedFields];
    }

    private function setAccountOwnership(int $id, int $userId, int $groupId, int $private): void
    {
        $accounts = $this->fixtures->get(AccountRepository::class);
        $account = $accounts->getById($id)->getData(Account::class);
        $accounts->update($id, $account->mutate([
            'userId' => $userId, 'userGroupId' => $groupId, 'isPrivate' => $private, 'isPrivateGroup' => 0,
        ]), true, true);
    }

    private array $onboardingDefaults = [];

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->onboardingDefaults);
    }

    public static function guardedWebEdits(): array
    {
        return [
            'user' => ['user/saveEdit/3', 'User', 3, AclActionsInterface::USER, [
                'name' => 'Synthetic protected user', 'login' => 'user_a', 'email' => 'user_a@syspass.org',
                'usergroup_id' => '2', 'userprofile_id' => '1',
            ], 'User updated'],
            'profile' => ['userProfile/saveEdit/3', 'UserProfile', 3, AclActionsInterface::PROFILE, [
                'profile_name' => 'Synthetic protected profile',
            ], 'Profile updated'],
            'group with nested savepoint' => ['userGroup/saveEdit/3', 'UserGroup', 3, AclActionsInterface::GROUP, [
                'name' => 'Synthetic protected group', 'users' => [3],
            ], 'Group updated'],
        ];
    }

    #[Test]
    #[DataProvider('guardedWebEdits')]
    public function concurrentFixtureWriteWaitsForWebEditAndCustomFields(
        string $route,
        string $table,
        int $id,
        int $module,
        array $fields,
        string $success
    ): void {
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $write = $other->prepare("UPDATE `$table` SET name = 'Synthetic competing edit' WHERE id = ?");
        $actorWrite = $other->prepare("UPDATE User SET notes = 'Synthetic actor metadata' WHERE id = ?");
        $override = \DI\decorate(function (CustomFieldDataService $production) use ($write, $actorWrite, $id): CustomFieldDataService {
            $observer = $this->createMock(CustomFieldDataService::class);
            $observer->expects(self::once())->method('updateOrCreate')->willReturnCallback(
                static function (CustomFieldData $field) use ($production, $write, $actorWrite, $id): void {
                    foreach ([[$actorWrite, 1], [$write, $id]] as [$statement, $fixtureId]) {
                        try {
                            $statement->execute([$fixtureId]);
                            self::fail('The fixture write must wait for the Web identity transaction');
                        } catch (\PDOException $exception) {
                            self::assertSame(1205, $exception->errorInfo[1] ?? null);
                        }
                    }
                    $production->updateOrCreate($field);
                }
            );
            return $observer;
        });

        $this->assertJsonOk($this->dispatch('post', $route, [], $fields + [
            'customfield' => [2 => 'Synthetic protected field'],
        ], [CustomFieldDataService::class => $override]), $success);

        $query = $other->prepare('SELECT data FROM CustomFieldData WHERE moduleId = ? AND itemId = ? AND definitionId = 2');
        $query->execute([$module, $id]);
        self::assertSame('Synthetic protected field', $query->fetchColumn());
        self::assertTrue($actorWrite->execute([1]));
        self::assertTrue($write->execute([$id]));
        self::assertSame(1, $write->rowCount());
    }

    #[Test]
    public function recoveryEmailObservesTheCommittedUserEditAndToken(): void
    {
        $other = getDbHandler()->getConnection();
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('send')->willReturnCallback(static function () use ($other): void {
            self::assertSame('Synthetic recovery recipient', $other->query('SELECT name FROM User WHERE id = 3')->fetchColumn());
            self::assertSame(1, (int)$other->query('SELECT COUNT(*) FROM UserPassRecover WHERE userId = 3')->fetchColumn());
        });
        $recovery = \DI\decorate(function (UserPassRecoverService $production) use ($other): UserPassRecoverService {
            $observer = $this->createMock(UserPassRecoverService::class);
            $observer->expects(self::once())->method('requestForUserId')->willReturnCallback(
                static function (int $id) use ($other, $production): string {
                    $token = $production->requestForUserId($id);
                    self::assertSame(0, (int)$other->query('SELECT COUNT(*) FROM UserPassRecover WHERE userId = 3')->fetchColumn());
                    return $token;
                }
            );
            $observer->method('getMailMessage')->willReturnCallback($production->getMailMessage(...));
            return $observer;
        });
        $uri = $this->createStub(UriContextInterface::class);
        $uri->method('getWebUri')->willReturn('https://example.test');
        $response = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'Synthetic recovery recipient', 'login' => 'user_a', 'email' => 'user_a@syspass.org',
            'usergroup_id' => '2', 'userprofile_id' => '1', 'changepass_enabled' => '1',
        ], [MailService::class => $mail, UserPassRecoverService::class => $recovery, UriContextInterface::class => $uri]);
        $this->assertJsonOk($response, 'User updated');
    }

    #[Test]
    public function profileManagerCannotGrantCompositeHistoryPasswordAction(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccViewPass(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewHistory(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], [
            'profile_name' => 'Synthetic profile', 'profile_accviewhistory' => '1', 'profile_accviewpass' => '1',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertFalse(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccViewPass());
    }

    public static function combinedActionCases(): array
    {
        return [
            'restore' => [(new ProfileData())->setAccEdit(true), (new ProfileData())->setAccViewHistory(true), ['profile_accedit' => '1', 'profile_accviewhistory' => '1']],
            'global discovery' => [(new ProfileData())->setAccView(true), (new ProfileData())->setAccGlobalSearch(true), ['profile_accview' => '1', 'profile_accglobalsearch' => '1']],
            'creation with permission control' => [(new ProfileData())->setAccAdd(true), (new ProfileData())->setAccPermission(true), ['profile_accadd' => '1', 'profile_accpermissions' => '1']],
            'creation with private access' => [(new ProfileData())->setAccAdd(true), (new ProfileData())->setAccPrivate(true), ['profile_accadd' => '1', 'profile_accprivate' => '1']],
            'copy' => [(new ProfileData())->setAccView(true), (new ProfileData())->setAccAdd(true), ['profile_accview' => '1', 'profile_accadd' => '1']],
        ];
    }

    #[DataProvider('combinedActionCases')]
    #[Test]
    public function profileManagerCannotGrantCombinedActionTheyLack(ProfileData $managerProfile, ProfileData $previous, array $fields): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile->setMgmProfiles(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, $previous);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $before = $pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn();
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], ['profile_name' => 'Synthetic profile'] + $fields,
            [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertSame($before, $pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn());
    }

    #[Test]
    public function profileManagerCanGrantCombinedHistoryActionTheyHold(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccViewHistory(true)->setAccViewPass(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewHistory(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], [
            'profile_name' => 'Synthetic profile', 'profile_accviewhistory' => '1', 'profile_accviewpass' => '1',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Profile updated');
        self::assertTrue(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccViewPass());
    }

    #[Test]
    public function profileManagerCanGrantViewWhenTheirEditPermissionAlreadyIncludesView(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccEdit(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], [
            'profile_name' => 'Synthetic profile', 'profile_accview' => '1',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Profile updated');
        self::assertTrue(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccView());
    }

    public static function unassignedProfileEditCases(): array
    {
        return ['rename' => [false], 'grant unheld permission' => [true]];
    }

    #[DataProvider('unassignedProfileEditCases')]
    #[Test]
    public function profileManagerCanRenameUnassignedProfileWithoutChangingPermissions(bool $addPermission): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $fields = ['profile_name' => 'Renamed synthetic profile', 'profile_accviewpass' => '1'];
        if ($addPermission) {
            $fields['profile_accview'] = '1';
        }
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], $fields,
            [Context::class => $session, SessionContext::class => $session]);
        if ($addPermission) {
            $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        } else {
            $this->assertJsonOk($response, 'Profile updated');
        }
        $row = $pdo->query('SELECT name, profile FROM UserProfile WHERE id = 3')->fetch(\PDO::FETCH_ASSOC);
        if (!$addPermission) {
            self::assertSame('Renamed synthetic profile', $row['name']);
        }
        self::assertTrue(Serde::deserialize($row['profile'])->isAccViewPass());
        self::assertFalse(Serde::deserialize($row['profile'])->isAccView());
    }

    #[Test]
    public function accountAdministratorCanDelegateEffectiveAccountView(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2, true);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false, isAdminAcc: true));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], ['profile_name' => 'Synthetic profile', 'profile_accview' => '1'],
            [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Profile updated');
        self::assertTrue(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccView());
    }

    #[Test]
    public function accountAdministratorNeedsProfilePermissionToGrantPasswordCustomFieldVisibility(): void
    {
        $manager = (new ProfileData())->setMgmProfiles(true);
        $this->setProfile(2, $manager);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2, true);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(
            id: 2,
            userGroupId: 2,
            userProfileId: 2,
            isAdminApp: false,
            isAdminAcc: true
        ));
        $session->method('getUserProfile')->willReturn($manager);
        $overrides = [Context::class => $session, SessionContext::class => $session];
        $payload = ['profile_name' => 'Synthetic profile', 'profile_accviewpass' => '1'];

        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], $payload, $overrides);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        $query = 'SELECT profile FROM UserProfile WHERE id = 3';
        self::assertFalse(Serde::deserialize($this->fetchValue($query))->isAccViewPass());

        $this->setProfile(2, (clone $manager)->setAccViewPass(true));
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], $payload, $overrides);
        $this->assertJsonOk($response, 'Profile updated');
        self::assertTrue(Serde::deserialize($this->fetchValue($query))->isAccViewPass());

        // An account administrator can still grant history access to a profile
        // that already has password custom-field visibility.
        $this->setProfile(2, $manager);
        $payload['profile_accviewhistory'] = '1';
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], $payload, $overrides);
        $this->assertJsonOk($response, 'Profile updated');
        $updated = Serde::deserialize($this->fetchValue($query));
        self::assertTrue($updated->isAccViewPass());
        self::assertTrue($updated->isAccViewHistory());
    }

    #[Test]
    public function groupManagerCanCreateEmptyGroupForUserWithExistingAccountActions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, null);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userGroup/saveCreate', [], ['name' => 'Synthetic empty group', 'users' => [3]],
            [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Group added');
        $stmt = $pdo->query("SELECT id FROM UserGroup WHERE name = 'Synthetic empty group'");
        $groupId = (int)$stmt->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = ?');
        $stmt->execute([$groupId]);
        self::assertSame(1, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function groupManagerCanAddUserWithExistingAccountActionsToEmptyGroup(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, null);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic existing empty group']))->getLastId();
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userGroup/saveEdit/' . $groupId, [], ['name' => 'Synthetic existing empty group', 'users' => [3]],
            [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Group updated');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = ?');
        $stmt->execute([$groupId]);
        self::assertSame(1, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function primaryGroupChangeRequiresCurrentGroupManagementPermission(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $users = $this->fixtures->get(UserRepository::class);
        $users->updateMasterPassById(3, 'synthetic-mpass', 'synthetic-key');
        $users->updatePreferencesById(3, new UserPreferences(['lang' => 'en_US']));
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic empty primary group']))->getLastId();
        $credentials = $pdo->query('SELECT pass, hashSalt, mPass, mKey, preferences FROM User WHERE id = 3')->fetch(\PDO::FETCH_ASSOC);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $payload = [
            'name' => 'User A', 'login' => 'user_a', 'email' => 'user_a@syspass.org',
            'usergroup_id' => (string)$groupId, 'userprofile_id' => '3',
        ];
        $overrides = [Context::class => $session, SessionContext::class => $session];
        $this->assertJsonDenied($this->dispatch('post', 'user/saveEdit/3', [], $payload, $overrides), self::DENIED_MESSAGE);
        self::assertSame(2, (int)$pdo->query('SELECT userGroupId FROM User WHERE id = 3')->fetchColumn());
        $managerProfile->setMgmGroups(true);
        $this->setProfile(2, $managerProfile);
        $response = $this->dispatch('post', 'user/saveEdit/3', [], $payload, $overrides);
        $this->assertJsonOk($response, 'User updated');
        self::assertSame($groupId, (int)$pdo->query('SELECT userGroupId FROM User WHERE id = 3')->fetchColumn());
        self::assertSame($credentials, $pdo->query('SELECT pass, hashSalt, mPass, mKey, preferences FROM User WHERE id = 3')->fetch(\PDO::FETCH_ASSOC));
    }

    protected function buildContainer(\Klein\Request $request, array $definitionsOverride = []): \Psr\Container\ContainerInterface
    {
        $definitionsOverride[\SP\Domain\Account\Ports\AccountAclService::class] = \DI\autowire(\SP\Domain\Account\Services\AccountAcl::class);
        return parent::buildContainer($request, $definitionsOverride);
    }

    #[Test]
    public function profileManagerCannotEnableEditTogetherWithExistingUnheldPermissionControl(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccEdit(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccPermission(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], [
            'profile_name' => 'Synthetic profile', 'profile_accedit' => '1', 'profile_accpermissions' => '1',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertFalse(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccEdit());
    }

    #[Test]
    public function profileManagerCanGrantHeldPermissionWithoutAccountAccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccView(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $accountId = (int)$pdo->query('SELECT MIN(id) FROM Account')->fetchColumn();
        self::assertGreaterThan(0, $accountId);
        $this->setAccountOwnership($accountId, 3, 2, 1);

        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $payload = [
            'profile_name' => 'Synthetic delegated profile', 'profile_accview' => '1',
        ];
        $overrides = [Context::class => $session, SessionContext::class => $session];
        $this->setProfile(2, (clone $managerProfile)->setAccView(false));
        $this->assertJsonDenied(
            $this->dispatch('post', 'userProfile/saveEdit/3', [], $payload, $overrides),
            self::DENIED_MESSAGE
        );
        $this->setProfile(2, $managerProfile);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], $payload, $overrides);
        $this->assertJsonOk($response);
        self::assertTrue(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccView());
    }

    #[Test]
    public function profileAssignmentRequiresCurrentManagementAndDelegatedPermissions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true)->setAccView(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $newProfileId = $this->fixtures->get(UserProfileRepository::class)->create(
            (new UserProfile(['name' => 'Synthetic view profile']))->dehydrate((new ProfileData())->setAccView(true))
        )->getLastId();
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $accountId = (int)$pdo->query('SELECT MIN(id) FROM Account')->fetchColumn();
        $this->setAccountOwnership($accountId, 3, 2, 1);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $payload = [
            'name' => 'User A', 'login' => 'user_a', 'email' => 'user_a@syspass.org',
            'usergroup_id' => '2', 'userprofile_id' => (string)$newProfileId,
        ];
        $overrides = [Context::class => $session, SessionContext::class => $session];
        $this->assertJsonDenied($this->dispatch('post', 'user/saveEdit/3', [], $payload, $overrides), self::DENIED_MESSAGE);
        $managerProfile->setMgmProfiles(true);
        $this->setProfile(2, (clone $managerProfile)->setAccView(false));
        $this->assertJsonDenied($this->dispatch('post', 'user/saveEdit/3', [], $payload, $overrides), self::DENIED_MESSAGE);
        self::assertSame(3, (int)$pdo->query('SELECT userProfileId FROM User WHERE id = 3')->fetchColumn());
        $this->setProfile(2, $managerProfile);
        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $payload, $overrides), 'User updated');
        self::assertSame($newProfileId, (int)$pdo->query('SELECT userProfileId FROM User WHERE id = 3')->fetchColumn());
    }

    #[Test]
    public function profileManagerCanGrantAccountViewWhenAllPotentialAccountsAreVisible(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmProfiles(true)->setAccView(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userProfile/saveEdit/3', [], [
            'profile_name' => 'Synthetic delegated profile', 'profile_accview' => '1',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Profile updated');
        self::assertTrue(Serde::deserialize($pdo->query('SELECT profile FROM UserProfile WHERE id = 3')->fetchColumn())->isAccView());
    }

    #[Test]
    public function delegatedGroupDeletionHoldsAuthorizationThroughCleanup(): void
    {
        $profile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $profile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 2, 2);

        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($profile);
        $session->method('getCSRF')->willReturn(null);
        $overrides = [Context::class => $session, SessionContext::class => $session];

        $this->assertJsonOk($this->dispatch('post', 'userGroup/saveCreate', [], ['name' => 'Synthetic lifecycle'], $overrides));
        $groupId = (int)$this->fetchValue("SELECT id FROM UserGroup WHERE name = 'Synthetic lifecycle'");
        self::assertGreaterThan(0, $groupId);
        $this->assertJsonOk($this->dispatch('post', 'userGroup/saveEdit/' . $groupId, [], [
            'name' => 'Synthetic lifecycle', 'users' => [3],
        ], $overrides));
        self::assertSame(1, (int)$this->fetchValue("SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = $groupId"));

        $this->assertJsonOk($this->dispatch('post', 'userGroup/saveEdit/' . $groupId, [], [
            'name' => 'Synthetic lifecycle updated', 'users' => [3],
        ], $overrides));
        $this->fixtures->get(CustomFieldDataService::class)->create(new CustomFieldData([
            'moduleId' => AclActionsInterface::GROUP, 'itemId' => $groupId, 'definitionId' => 2,
            'data' => 'Synthetic group field',
        ]));
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $profileWrite = "UPDATE UserProfile SET name = 'Synthetic competing profile label' WHERE id = 2";
        $overrides[CustomFieldDataService::class] = \DI\decorate(
            function (CustomFieldDataService $production) use ($other, $profileWrite, $groupId): CustomFieldDataService {
                $observer = $this->createMock(CustomFieldDataService::class);
                $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                    ->willReturnCallback(static function (array $ids, int $module) use ($production, $other, $profileWrite): void {
                        try {
                            $other->exec($profileWrite);
                            self::fail('The authorization profile must stay locked until group cleanup commits');
                        } catch (\PDOException $exception) {
                            self::assertSame(1205, $exception->errorInfo[1] ?? null);
                        }
                        $production->delete($ids, $module);
                    });
                return $observer;
            }
        );

        $this->assertJsonOk($this->dispatch('post', 'userGroup/delete/' . $groupId, [], [], $overrides));
        self::assertSame(0, (int)$this->fetchValue("SELECT COUNT(*) FROM UserGroup WHERE id = $groupId"));
        self::assertSame(0, (int)$this->fetchValue("SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = $groupId"));
        $fieldCount = 'SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ' . AclActionsInterface::GROUP
            . ' AND itemId = ' . $groupId;
        self::assertSame(0, (int)$this->fetchValue($fieldCount));
        self::assertSame(1, $other->exec($profileWrite));
    }

    #[Test]
    public function groupUsageReadHoldsMembershipLockThroughDeletionAndCleanup(): void
    {
        $profile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $profile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 2, 2);
        $group = new UserGroup(['name' => 'Synthetic usage lock group']);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create($group)->getLastId();
        $this->fixtures->get(UserToUserGroupRepository::class)->add($groupId, [3]);
        $this->fixtures->get(CustomFieldDataService::class)->create(new CustomFieldData([
            'moduleId' => AclActionsInterface::GROUP, 'itemId' => $groupId, 'definitionId' => 2,
            'data' => 'Synthetic cleanup field',
        ]));

        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($profile);
        $session->method('getCSRF')->willReturn(null);

        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $lock = $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? AND userId = 3 FOR UPDATE');
        $lockResults = [];
        $probeMembershipLock = static function () use ($other, $lock, $groupId, &$lockResults): void {
            $lockResults[] = self::probeLock($other, $lock, $groupId);
        };

        $groups = \DI\decorate(
            function (UserGroupRepository $production) use ($groupId, $probeMembershipLock): UserGroupRepository {
                $observer = $this->createMock(UserGroupRepository::class);
                $observer->expects(self::once())->method('getUsageTypesForUpdate')->with($groupId)->willReturnCallback(
                    static function (int $id) use ($production, $probeMembershipLock): array {
                        $usage = $production->getUsageTypesForUpdate($id);
                        $probeMembershipLock();
                        return $usage;
                    }
                );
                $observer->expects(self::once())->method('delete')->with($groupId)
                    ->willReturnCallback($production->delete(...));
                return $observer;
            }
        );
        $fields = \DI\decorate(
            function (CustomFieldDataService $production) use ($groupId, $probeMembershipLock): CustomFieldDataService {
                $observer = $this->createMock(CustomFieldDataService::class);
                $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                    ->willReturnCallback(static function (array $ids, int $module) use ($production, $probeMembershipLock): void {
                        $production->delete($ids, $module);
                        $probeMembershipLock();
                    });
                return $observer;
            }
        );

        $response = $this->dispatch('post', 'userGroup/delete/' . $groupId, [], [], [
            Context::class => $session,
            SessionContext::class => $session,
            UserGroupRepository::class => $groups,
            CustomFieldDataService::class => $fields,
        ]);
        $this->assertJsonOk($response, 'Group deleted');
        self::assertSame(0, (int)$other->query("SELECT COUNT(*) FROM UserGroup WHERE id = $groupId")->fetchColumn());
        $fieldCount = 'SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ' . AclActionsInterface::GROUP
            . ' AND itemId = ' . $groupId;
        self::assertSame(0, (int)$other->query($fieldCount)->fetchColumn());

        $other->beginTransaction();
        try {
            $lock->execute([$groupId]);
            self::assertFalse($lock->fetchColumn());
        } finally {
            $other->rollBack();
        }
        self::assertSame([1205, 1205], $lockResults, 'Lock probes after the usage read and after cleanup');
    }

    #[Test]
    public function batchDeletionLocksEmptyReferenceRanges(): void
    {
        $profile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $profile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $repository = $this->fixtures->get(UserGroupRepository::class);
        $groupIds = [
            $repository->create(new UserGroup(['name' => 'Synthetic batch group one']))->getLastId(),
            $repository->create(new UserGroup(['name' => 'Synthetic batch group two']))->getLastId(),
        ];
        foreach ($groupIds as $groupId) {
            $this->fixtures->get(CustomFieldDataService::class)->create(new CustomFieldData([
                'moduleId' => AclActionsInterface::GROUP, 'itemId' => $groupId, 'definitionId' => 2,
                'data' => 'Synthetic batch cleanup field',
            ]));
        }

        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($profile);
        $session->method('getCSRF')->willReturn(null);

        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $probes = [
            $groupIds[0] => [
                'Primary user group' => $other->prepare('UPDATE User SET userGroupId = ? WHERE id = 4'),
                'Account sharing' => $other->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId) VALUES (1, ?)'),
                'Account ownership' => $other->prepare('UPDATE Account SET userGroupId = ? WHERE id = 1'),
            ],
            $groupIds[1] => [
                'Secondary membership' => $other->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (3, ?)'),
                'Item preset' => $other->prepare("INSERT INTO ItemPreset (type, userGroupId, hash) VALUES ('account', ?, 'synthetic-batch-gap')"),
                'Account history' => $other->prepare('UPDATE AccountHistory SET userGroupId = ? WHERE id = 3'),
            ],
        ];
        foreach ($probes as $groupId => $references) {
            foreach ($references as $reference => $statement) {
                self::assertNull(self::probeLock($other, $statement, $groupId), $reference . ' fixture write before the request');
            }
        }

        $groupCount = $other->prepare('SELECT COUNT(*) FROM UserGroup WHERE id IN (?, ?)');
        $fieldCount = $other->prepare('SELECT COUNT(*) FROM CustomFieldData WHERE itemId IN (?, ?) AND moduleId = ?');
        $checkedGroupIds = [];
        $groups = \DI\decorate(
            function (UserGroupRepository $production) use ($groupIds, $probes, $other, &$checkedGroupIds): UserGroupRepository {
                $observer = $this->createMock(UserGroupRepository::class);
                $observer->method('getUsageTypesForUpdate')->willReturnCallback(
                    static function (int $id) use ($production, $probes, $other, &$checkedGroupIds): array {
                        $checkedGroupIds[] = $id;
                        $usage = $production->getUsageTypesForUpdate($id);
                        self::assertSame([], $usage);
                        // Probe before other authorization reads or the DELETE can acquire locks.
                        foreach ($probes[$id] as $reference => $statement) {
                            self::assertSame(1205, self::probeLock($other, $statement, $id), $reference . ' reference range');
                        }

                        return $usage;
                    }
                );
                $observer->expects(self::once())->method('deleteByIdBatch')
                    ->willReturnCallback(static function (array $ids) use (
                        $production, $groupIds, $probes, $other, &$checkedGroupIds
                    ): QueryResult {
                        self::assertEqualsCanonicalizing($groupIds, $ids);
                        self::assertEqualsCanonicalizing($groupIds, $checkedGroupIds);
                        // Recheck account sharing and item presets after all authorization reads.
                        self::assertSame(1205, self::probeLock($other, $probes[$groupIds[0]]['Account sharing'], $groupIds[0]));
                        self::assertSame(1205, self::probeLock($other, $probes[$groupIds[1]]['Item preset'], $groupIds[1]));
                        return $production->deleteByIdBatch($ids);
                    });
                return $observer;
            }
        );
        $fields = \DI\decorate(
            function (CustomFieldDataService $production) use ($groupIds, $groupCount, $fieldCount): CustomFieldDataService {
                $observer = $this->createMock(CustomFieldDataService::class);
                $observer->expects(self::once())->method('delete')
                    ->willReturnCallback(static function (array $ids, int $module) use ($production, $groupIds, $groupCount, $fieldCount): void {
                        self::assertEqualsCanonicalizing($groupIds, $ids);
                        self::assertSame(AclActionsInterface::GROUP, $module);
                        $production->delete($ids, $module);
                        $groupCount->execute($ids);
                        self::assertSame(2, (int)$groupCount->fetchColumn(), 'Deletion is still uncommitted');
                        $fieldCount->execute([...$ids, $module]);
                        self::assertSame(2, (int)$fieldCount->fetchColumn(), 'Cleanup is still uncommitted');
                    });
                return $observer;
            }
        );

        $response = $this->dispatch('post', 'userGroup/delete', [], ['items' => $groupIds], [
            Context::class => $session,
            SessionContext::class => $session,
            UserGroupRepository::class => $groups,
            CustomFieldDataService::class => $fields,
        ]);
        $this->assertJsonOk($response, 'Groups deleted');

        $groupCount->execute($groupIds);
        self::assertSame(0, (int)$groupCount->fetchColumn());
        $fieldCount->execute([...$groupIds, AclActionsInterface::GROUP]);
        self::assertSame(0, (int)$fieldCount->fetchColumn());
    }

    #[Test]
    #[DataProvider('protectedDeletionReferences')]
    public function deniedBatchDeletionPreservesGroupsMembershipsAndCustomFieldsUnderContention(
        string $reference,
        \Closure $seedReference
    ): void
    {
        ['session' => $session, 'groupNames' => $groupNames, 'expectedFields' => $expectedFields] =
            $this->createDelegatedDeletionFixture(['Synthetic removable group', 'Synthetic referenced group']);
        [$removableId, $referencedId] = array_keys($groupNames);
        $seedReference($this, $referencedId);

        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $lockProbes = [
            $removableId => $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? AND userId = 3 FOR UPDATE'),
            $referencedId => $other->prepare("SELECT userGroupId FROM `$reference` WHERE userGroupId = ? FOR UPDATE"),
        ];
        $lockResults = [];
        $observer = \DI\decorate(
            function (UserGroupRepository $production) use ($reference, $referencedId, $other, $lockProbes, &$lockResults): UserGroupRepository {
                $repository = $this->createMock(UserGroupRepository::class);
                $repository->expects(self::exactly(2))->method('getUsageTypesForUpdate')->willReturnCallback(
                    static function (int $id) use ($production, $reference, $referencedId, $other, $lockProbes, &$lockResults): array {
                        $usage = $production->getUsageTypesForUpdate($id);
                        if ($id === $referencedId) {
                            self::assertEqualsCanonicalizing(['UserGroup', $reference], $usage);
                            foreach ($lockProbes as $groupId => $statement) {
                                $lockResults[] = self::probeLock($other, $statement, $groupId);
                            }
                        }

                        return $usage;
                    }
                );
                $repository->method('deleteByIdBatch')->willReturnCallback($production->deleteByIdBatch(...));
                return $repository;
            }
        );
        $ids = [$removableId, $referencedId];
        $response = $this->dispatch('post', 'userGroup/delete', [], ['items' => $ids], [
            Context::class => $session,
            SessionContext::class => $session,
            UserGroupRepository::class => $observer,
        ]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertSame([1205, 1205], $lockResults, 'Both fixture rows should stay locked until the batch is denied');

        $savedGroups = $other->prepare('SELECT id, name FROM UserGroup WHERE id IN (?, ?) ORDER BY id');
        $savedGroups->execute($ids);
        self::assertSame($groupNames, $savedGroups->fetchAll(\PDO::FETCH_KEY_PAIR));
        $savedMembers = $other->prepare('SELECT userGroupId, userId FROM UserToUserGroup WHERE userGroupId IN (?, ?) ORDER BY userGroupId');
        $savedMembers->execute($ids);
        self::assertEquals([[$removableId, 3], [$referencedId, 3]], $savedMembers->fetchAll(\PDO::FETCH_NUM));
        $savedFields = $other->prepare(
            'SELECT moduleId, itemId, definitionId, data, `key` FROM CustomFieldData
             WHERE itemId IN (?, ?) AND moduleId = ? ORDER BY itemId, definitionId'
        );
        $savedFields->execute([...$ids, AclActionsInterface::GROUP]);
        self::assertSame($expectedFields, $savedFields->fetchAll(\PDO::FETCH_ASSOC));

        $other->beginTransaction();
        try {
            $lockProbes[$removableId]->execute([$removableId]);
            self::assertSame(3, (int)$lockProbes[$removableId]->fetchColumn());
            $lockProbes[$referencedId]->execute([$referencedId]);
            self::assertSame([$referencedId], $lockProbes[$referencedId]->fetchAll(\PDO::FETCH_COLUMN));
        } finally {
            $other->rollBack();
        }
    }

    /** @return iterable<string, array{string, \Closure(self, int): void}> */
    public static function protectedDeletionReferences(): iterable
    {
        yield 'primary user group' => [
            'User', static fn(self $test, int $groupId) => $test->setOrdinaryFixtureUser(4, null, $groupId),
        ];
        yield 'account sharing' => [
            'AccountToUserGroup',
            static fn(self $test, int $groupId) => $test->fixtures->get(AccountToUserGroupRepository::class)->addByType(1, [$groupId]),
        ];
        yield 'account ownership' => [
            'Account', static fn(self $test, int $groupId) => $test->setAccountOwnership(1, 1, $groupId, 0),
        ];
        yield 'item preset' => [
            'ItemPreset',
            static function (self $test, int $groupId): void {
                $test->itemPresetRepository()->create(new ItemPreset([
                    'type' => 'permission', 'userGroupId' => $groupId, 'fixed' => 0, 'priority' => 0,
                ]));
            },
        ];
        yield 'account history' => [
            'AccountHistory',
            static function (self $test, int $groupId): void {
                $account = $test->fixtures->get(AccountRepository::class)->getById(1)->getData(Account::class);
                $historicalAccount = $account->mutate(['userGroupId' => $groupId]);
                $test->fixtures->get(AccountHistoryRepository::class)->create(
                    new AccountHistoryCreateDto($historicalAccount, false, true, 'synthetic-history')
                );
            },
        ];
    }

    #[Test]
    #[DataProvider('deletionRequests')]
    public function deletionRestoresRowsAndReleasesLocksWhenCleanupFails(bool $batch): void
    {
        $names = $batch
            ? ['Synthetic rollback group one', 'Synthetic rollback group two']
            : ['Synthetic single rollback group'];
        ['session' => $session, 'groupNames' => $groupNames, 'expectedFields' => $expectedFields] =
            $this->createDelegatedDeletionFixture($names);
        $ids = array_keys($groupNames);
        $groups = $this->fixtures->get(UserGroupRepository::class);
        $memberships = $this->fixtures->get(UserToUserGroupRepository::class);

        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $memberLock = $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? AND userId = 3 FOR UPDATE');
        $fieldLock = $other->prepare(
            'SELECT itemId FROM CustomFieldData WHERE itemId = ? AND definitionId = 2 AND moduleId = '
            . AclActionsInterface::GROUP . ' FOR UPDATE'
        );
        $failureMessage = 'Synthetic failure after group custom-field cleanup';
        $cleanup = \DI\decorate(
            function (CustomFieldDataService $production) use (
                $ids, $groups, $memberships, $other, $memberLock, $fieldLock, $failureMessage
            ): CustomFieldDataService {
                $observer = $this->createMock(CustomFieldDataService::class);
                $observer->expects(self::once())->method('delete')->willReturnCallback(
                    static function (array $deletedIds, int $module) use (
                        $production, $ids, $groups, $memberships, $other, $memberLock, $fieldLock, $failureMessage
                    ): never {
                        self::assertEqualsCanonicalizing($ids, $deletedIds);
                        self::assertSame(AclActionsInterface::GROUP, $module);
                        $production->delete($deletedIds, $module);
                        foreach ($ids as $id) {
                            self::assertSame(0, $groups->getById($id)->getNumRows());
                            self::assertSame(0, $memberships->getById($id)->getNumRows());
                            self::assertSame([], $production->getBy($module, $id));
                        }
                        self::assertSame(1205, self::probeLock($other, $memberLock, $ids[0]));
                        self::assertSame(1205, self::probeLock($other, $fieldLock, $ids[0]));
                        throw QueryException::error($failureMessage);
                    }
                );
                return $observer;
            }
        );
        $route = $batch ? 'userGroup/delete' : 'userGroup/delete/' . $ids[0];
        $payload = $batch ? ['items' => $ids] : [];
        $response = $this->dispatch('post', $route, [], $payload, [
            Context::class => $session,
            SessionContext::class => $session,
            CustomFieldDataService::class => $cleanup,
        ]);
        $this->assertResponseWasDispatched($response);
        $json = $this->decodeJson($response['body']);
        self::assertSame('ERROR', $json['status'] ?? null);
        self::assertSame($failureMessage, $json['description'] ?? null);

        $this->assertRestoredDeletionRows($other, $groupNames, $expectedFields);
    }

    /**
     * @param array<int, string> $groupNames
     * @param list<array{moduleId: int, itemId: int, definitionId: int, data: string, key: null}> $expectedFields
     */
    private function assertRestoredDeletionRows(\PDO $other, array $groupNames, array $expectedFields): void
    {
        $ids = array_keys($groupNames);
        $expectedGroups = [];
        foreach ($groupNames as $id => $name) {
            $expectedGroups[] = [$id, $name, self::DELETION_FIXTURE_DESCRIPTION];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $other->beginTransaction();
        try {
            // Locking reads verify the restored rows are also unlocked by the failed request.
            $restoredGroups = $other->prepare(
                "SELECT id, name, description FROM UserGroup WHERE id IN ($placeholders) ORDER BY id FOR UPDATE"
            );
            $restoredGroups->execute($ids);
            self::assertSame($expectedGroups, $restoredGroups->fetchAll(\PDO::FETCH_NUM));
            $restoredMembers = $other->prepare(
                "SELECT userGroupId, userId FROM UserToUserGroup WHERE userGroupId IN ($placeholders) ORDER BY userGroupId FOR UPDATE"
            );
            $restoredMembers->execute($ids);
            self::assertSame(array_map(static fn(int $id): array => [$id, 3], $ids), $restoredMembers->fetchAll(\PDO::FETCH_NUM));
            $restoredFields = $other->prepare(
                "SELECT moduleId, itemId, definitionId, data, `key` FROM CustomFieldData
                 WHERE itemId IN ($placeholders) AND moduleId = ? ORDER BY itemId, definitionId FOR UPDATE"
            );
            $restoredFields->execute([...$ids, AclActionsInterface::GROUP]);
            self::assertSame($expectedFields, $restoredFields->fetchAll(\PDO::FETCH_ASSOC));
        } finally {
            $other->rollBack();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function deletionRequests(): iterable
    {
        yield 'single deletion' => [false];
        yield 'batch deletion' => [true];
    }

    #[Test]
    #[DataProvider('deletionRequests')]
    public function deletionRollsBackWhenCustomFieldCleanupTimesOut(bool $batch): void
    {
        $names = $batch
            ? ['Synthetic cleanup timeout one', 'Synthetic cleanup timeout two']
            : ['Synthetic single cleanup timeout'];
        ['session' => $session, 'groupNames' => $groupNames, 'expectedFields' => $expectedFields] =
            $this->createDelegatedDeletionFixture($names);
        $ids = array_keys($groupNames);
        $blockedGroupId = $ids[array_key_last($ids)];
        $groups = $this->fixtures->get(UserGroupRepository::class);
        $memberships = $this->fixtures->get(UserToUserGroupRepository::class);
        $this->db->runQueryRaw('SET SESSION innodb_lock_wait_timeout = 1');
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $fieldLock = $other->prepare(
            'SELECT itemId FROM CustomFieldData WHERE moduleId = ? AND itemId = ? AND definitionId = 2 FOR UPDATE'
        );
        $cleanup = \DI\decorate(
            function (CustomFieldDataService $production) use ($ids, $groups, $memberships): CustomFieldDataService {
                $observer = $this->createMock(CustomFieldDataService::class);
                $observer->expects(self::once())->method('delete')->willReturnCallback(
                    static function (array $deletedIds, int $module) use ($production, $ids, $groups, $memberships): void {
                        self::assertEqualsCanonicalizing($ids, $deletedIds);
                        self::assertSame(AclActionsInterface::GROUP, $module);
                        foreach ($ids as $id) {
                            self::assertSame(0, $groups->getById($id)->getNumRows());
                            self::assertSame(0, $memberships->getById($id)->getNumRows());
                        }

                        try {
                            $production->delete($deletedIds, $module);
                            self::fail('MariaDB should reject cleanup while the second connection holds the field lock');
                        } catch (ServiceException $exception) {
                            self::assertServiceLockWaitTimeout($exception);
                            throw $exception;
                        }
                    }
                );
                return $observer;
            }
        );

        $route = $batch ? 'userGroup/delete' : 'userGroup/delete/' . $ids[0];
        $payload = $batch ? ['items' => $ids] : [];
        $other->beginTransaction();
        try {
            $fieldLock->execute([AclActionsInterface::GROUP, $blockedGroupId]);
            self::assertSame($blockedGroupId, $fieldLock->fetchColumn());
            $fieldLock->closeCursor();
            $response = $this->dispatch('post', $route, [], $payload, [
                Context::class => $session,
                SessionContext::class => $session,
                CustomFieldDataService::class => $cleanup,
            ]);
        } finally {
            $other->rollBack();
        }

        $this->assertResponseWasDispatched($response);
        $json = $this->decodeJson($response['body']);
        self::assertSame('ERROR', $json['status'] ?? null);
        self::assertIsString($json['description'] ?? null);
        $this->assertRestoredDeletionRows($other, $groupNames, $expectedFields);
    }

    #[Test]
    #[DataProvider('deletionRequests')]
    public function deletionRollsBackWhenGroupDeleteTimesOut(bool $batch): void
    {
        $names = $batch
            ? ['Synthetic DELETE timeout one', 'Synthetic DELETE timeout two']
            : ['Synthetic single DELETE timeout'];
        ['session' => $session, 'groupNames' => $groupNames, 'expectedFields' => $expectedFields] =
            $this->createDelegatedDeletionFixture($names);
        $ids = array_keys($groupNames);
        $blockedGroupId = $ids[array_key_last($ids)];
        $this->db->runQueryRaw('SET SESSION innodb_lock_wait_timeout = 1');
        $other = getDbHandler()->getConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $groupLock = $other->prepare('SELECT id FROM UserGroup WHERE id = ? FOR UPDATE');
        $groups = \DI\decorate(
            function (UserGroupRepository $production) use ($batch, $ids): UserGroupRepository {
                $observer = $this->createMock(UserGroupRepository::class);
                $observer->method('getUsageTypesForUpdate')->willReturnCallback($production->getUsageTypesForUpdate(...));
                $delete = $batch ? $production->deleteByIdBatch(...) : $production->delete(...);
                $observer->expects(self::once())->method($batch ? 'deleteByIdBatch' : 'delete')->willReturnCallback(
                    static function (int|array $target) use ($delete, $ids): never {
                        self::assertEqualsCanonicalizing($ids, (array)$target);
                        try {
                            $delete($target);
                            self::fail('MariaDB should reject the DELETE while the second connection holds the group lock');
                        } catch (QueryException $exception) {
                            self::assertQueryLockWaitTimeout($exception);
                            throw $exception;
                        }
                    }
                );
                return $observer;
            }
        );
        $fields = $this->createMock(CustomFieldDataService::class);
        $fields->expects(self::never())->method('delete');

        $route = $batch ? 'userGroup/delete' : 'userGroup/delete/' . $ids[0];
        $payload = $batch ? ['items' => $ids] : [];
        $other->beginTransaction();
        try {
            $groupLock->execute([$blockedGroupId]);
            self::assertSame($blockedGroupId, $groupLock->fetchColumn());
            $groupLock->closeCursor();
            $response = $this->dispatch('post', $route, [], $payload, [
                Context::class => $session,
                SessionContext::class => $session,
                UserGroupRepository::class => $groups,
                CustomFieldDataService::class => $fields,
            ]);
        } finally {
            $other->rollBack();
        }

        $this->assertResponseWasDispatched($response);
        $json = $this->decodeJson($response['body']);
        self::assertSame('ERROR', $json['status'] ?? null);
        self::assertIsString($json['description'] ?? null);
        $this->assertRestoredDeletionRows($other, $groupNames, $expectedFields);
    }

    #[Test]
    public function managerCanAddMemberToAnotherGroupWhenManagerOwnsItsAccount(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $profile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 2, 2);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic permitted group']))->getLastId();
        $accountId = (int)$pdo->query('SELECT MIN(id) FROM Account')->fetchColumn();
        $this->setAccountOwnership($accountId, 2, $groupId, 0);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($profile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userGroup/saveEdit/' . $groupId, [], [
            'name' => 'Synthetic permitted group', 'users' => [3],
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Group updated');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = ?');
        $stmt->execute([$groupId]);
        self::assertSame(1, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function managerCanCreateEmptyGroupWithUserWhoHasAdditionalManagementActions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setMgmUsers(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 1);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userGroup/saveCreate', [], [
            'name' => 'Synthetic empty group', 'users' => [3],
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Group added');
        $groupId = (int)$pdo->query("SELECT id FROM UserGroup WHERE name = 'Synthetic empty group'")->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM UserToUserGroup WHERE userId = 3 AND userGroupId = ?');
        $stmt->execute([$groupId]);
        self::assertSame(1, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function managerCanDeleteUnreferencedGroupWithMemberWhoHasAdditionalPermissions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmGroups(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 1);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic disposable group']))->getLastId();
        $this->fixtures->get(UserToUserGroupRepository::class)->add($groupId, [3]);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'userGroup/delete/' . $groupId, [], [], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'Group deleted');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM UserGroup WHERE id = ?');
        $stmt->execute([$groupId]);
        self::assertSame(0, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function userManagerCanDeleteOrdinaryUserWithAdditionalPermissions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, (new ProfileData())->setAccViewPass(true));
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $targetId = $this->fixtures->get(UserRepository::class)->create(new User([
            'name' => 'Synthetic user', 'userGroupId' => 1, 'login' => 'synthetic-user',
            'pass' => 'synthetic-pass', 'email' => 'synthetic@example.test', 'userProfileId' => 3,
        ]))->getLastId();
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'user/delete/' . $targetId, [], [], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonOk($response, 'User deleted');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM User WHERE id = ?');
        $stmt->execute([$targetId]);
        self::assertSame(0, (int)$stmt->fetchColumn());
    }

    #[Test]
    public function userManagerCanOnboardAndResetOrdinaryUserUsingConfiguredDefaults(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic new user group']))->getLastId();
        $this->onboardingDefaults = [
            'getLocalUserDefaultGroup' => $groupId,
            'getLocalUserDefaultProfile' => 3,
        ];
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $payload = [
            'name' => 'Synthetic user', 'login' => 'synthetic-new', 'email' => 'synthetic-new@example.test',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ];
        $overrides = [Context::class => $session, SessionContext::class => $session];
        foreach (['usergroup_id' => '2', 'userprofile_id' => '2'] as $name => $value) {
            $this->assertJsonDenied(
                $this->dispatch('post', 'user/saveCreate', [], $payload + [$name => $value], $overrides),
                self::DENIED_MESSAGE
            );
        }
        $response = $this->dispatch('post', 'user/saveCreate', [], $payload, $overrides);
        $this->assertJsonOk($response, 'User added');
        $stmt = $pdo->prepare('SELECT userGroupId, userProfileId, isAdminApp, isAdminAcc FROM User WHERE login = ?');
        $stmt->execute(['synthetic-new']);
        self::assertSame([$groupId, 3, 0, 0], array_map('intval', $stmt->fetch(\PDO::FETCH_NUM)));

        $created = $pdo->query("SELECT id, pass FROM User WHERE login = 'synthetic-new'")->fetch(\PDO::FETCH_ASSOC);
        $reset = $this->dispatch('post', 'user/saveEditPass/' . $created['id'], [], [
            'password' => 'SyntheticReset1!', 'password_repeat' => 'SyntheticReset1!',
        ], $overrides);
        $this->assertJsonOk($reset, 'Password updated');
        $updated = $pdo->query("SELECT pass, isChangedPass FROM User WHERE login = 'synthetic-new'")->fetch(\PDO::FETCH_ASSOC);
        self::assertNotSame($created['pass'], $updated['pass']);
        self::assertSame(1, (int)$updated['isChangedPass']);
    }

    #[Test]
    public function userManagerWithoutOnboardingDefaultsCannotChooseGroupOrProfile(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, new ProfileData());
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic restricted user group']))->getLastId();
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'user/saveCreate', [], [
            'name' => 'Synthetic user', 'login' => 'synthetic-new', 'email' => 'synthetic-new@example.test',
            'usergroup_id' => (string)$groupId, 'userprofile_id' => '3',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM User WHERE login = 'synthetic-new'")->fetchColumn());
    }

    #[Test]
    public function userManagerCannotGrantPrimaryGroupControlFromEditableShare(): void
    {
        $pdo = getDbHandler()->getConnection();
        $managerProfile = (new ProfileData())->setMgmUsers(true)->setAccPermission(true);
        $recipientProfile = (new ProfileData())->setAccPermission(true);
        $this->setProfile(2, $managerProfile);
        $this->setProfile(3, $recipientProfile);
        $this->setOrdinaryFixtureUser(2, 2, 2);
        $this->setOrdinaryFixtureUser(3, 3, 2);
        $groupId = $this->fixtures->get(UserGroupRepository::class)->create(new UserGroup(['name' => 'Synthetic account group']))->getLastId();
        $accountId = (int)$pdo->query('SELECT MIN(id) FROM Account')->fetchColumn();
        $this->setAccountOwnership($accountId, 1, $groupId, 0);
        $grants = $this->fixtures->get(AccountToUserRepository::class);
        $grants->deleteByAccountId($accountId);
        $grants->addByType($accountId, [2], true);
        $session = $this->createStub(SessionContext::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('getUserData')->willReturn(new UserDto(id: 2, userProfileId: 2, userGroupId: 2, isAdminApp: false));
        $session->method('getUserProfile')->willReturn($managerProfile);
        $session->method('getCSRF')->willReturn(null);
        $response = $this->dispatch('post', 'user/saveEdit/3', [], [
            'name' => 'User A', 'login' => 'user_a', 'email' => 'user_a@syspass.org',
            'usergroup_id' => (string)$groupId, 'userprofile_id' => '3',
        ], [Context::class => $session, SessionContext::class => $session]);
        $this->assertJsonDenied($response, self::DENIED_MESSAGE);
        self::assertSame(2, (int)$pdo->query('SELECT userGroupId FROM User WHERE id = 3')->fetchColumn());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewRendersFixtureGroupAndUsage(): void
    {
        $result = $this->dispatch('get', 'userGroup/view/1');

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('Admins', $html);
        self::assertStringContainsString('sysPass Admins', $html);
        self::assertStringContainsString('sysPass demo (demo)', $html);
        self::assertStringContainsString('frmGroups', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editRendersFixtureGroupForm(): void
    {
        $result = $this->dispatch('get', 'userGroup/edit/1');

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('Admins', $html);
        self::assertStringContainsString('sysPass Admins', $html);
        self::assertStringContainsString('userGroup/saveEdit/1', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function saveEditPersistsGroupChanges(): void
    {
        $result = $this->dispatch(
            'post',
            'userGroup/saveEdit/1',
            [],
            [
                'name' => 'DB Group',
                'description' => 'Updated by integration test',
                'users' => ['1'],
            ]
        );

        $this->assertJsonOk($result, 'Group updated');

        self::assertSame('DB Group', $this->fetchValue('SELECT name FROM UserGroup WHERE id = 1'));
        self::assertSame(
            'Updated by integration test',
            $this->fetchValue('SELECT description FROM UserGroup WHERE id = 1')
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewIsDeniedWithoutGroupViewAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'userGroup/view/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::GROUP_VIEW)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editIsDeniedWithoutGroupEditAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'userGroup/edit/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::GROUP_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveEditIsDeniedWithoutGroupEditAccessAndDoesNotMutateData(): void
    {
        $result = $this->dispatch(
            'post',
            'userGroup/saveEdit/1',
            [],
            ['name' => 'Hacked', 'description' => 'Hacked'],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::GROUP_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        self::assertSame('Admins', $this->fetchValue('SELECT name FROM UserGroup WHERE id = 1'));
        self::assertSame('sysPass Admins', $this->fetchValue('SELECT description FROM UserGroup WHERE id = 1'));
    }
}
