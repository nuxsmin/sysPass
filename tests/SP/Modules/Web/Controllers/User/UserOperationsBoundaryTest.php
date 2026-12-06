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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SP\Core\Acl\Acl;
use SP\Core\Bootstrap\Path;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Category\Ports\CategoryService;
use SP\Domain\Client\Ports\ClientService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\Tag\Ports\TagService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserGroupService;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Infrastructure\File\FileSystem;
use SP\Tests\IntegrationTestCase;

use function DI\decorate;
use function DI\factory;

/**
 * Boundary & HTTP dispatch characterization tests for Identity, UserSettings, AccessManager, and Items/* controllers:
 * - Anonymous & incomplete-session rejection across User, UserGroup, UserProfile, UserSettings, AccessManager, Items/*
 * - Real Acl gating on User/UserGroup/UserProfile vs self USER_EDIT_PASS exception in Acl::checkUserAccess
 * - User\DeleteController bypassing UserForm::checkDelete() (allows self-deletion and empty batch [])
 * - Non-admin user managers cannot create or edit users with elevated privileges
 * - UserForm::checkCommon() skipping name/login/email checks when isLdap=1
 * - Demo user form errors and safe handling of failed user edits
 * - UserSettingsGeneral/SaveController accepting invalid theme/locale & non-positive resultsPerPage
 * - Items/* controllers lacking ACL checks (categories, clients, tags, accountsUser) while invalidating
 *   expired sessions under NO_SESSION_ACTIVITY
 */
#[Group('integration')]
final class UserOperationsBoundaryTest extends IntegrationTestCase
{
    private bool $sessionLoggedIn = true;
    private bool $sessionAuthCompleted = true;
    private ?UserDto $sessionUser = null;
    private ?ProfileData $sessionProfile = null;
    private int $sessionLastActivity = 0;
    private ?int $sessionTimeout = null;
    private array $configOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionLoggedIn = true;
        $this->sessionAuthCompleted = true;
        $this->sessionUser = $this->makeUserDto(1, false);
        $this->sessionProfile = (new ProfileData())
            ->setMgmUsers(true)
            ->setMgmGroups(true)
            ->setMgmProfiles(true);
        $this->sessionLastActivity = time();
        $this->sessionTimeout = 3600;
        $this->configOverrides = [
            'isDemoEnabled' => false,
            'getAccountCount' => 10,
            'getSessionTimeout' => 3600,
        ];
    }

    public static function identityAndItemsRoutesProvider(): array
    {
        return [
            'accessManager/index' => ['get', 'accessManager/index'],
            'user/search' => ['get', 'user/search'],
            'user/create' => ['get', 'user/create'],
            'user/edit/2' => ['get', 'user/edit/2'],
            'user/editPass/2' => ['get', 'user/editPass/2'],
            'user/saveCreate' => ['post', 'user/saveCreate'],
            'user/saveEdit/2' => ['post', 'user/saveEdit/2'],
            'user/saveEditPass/2' => ['post', 'user/saveEditPass/2'],
            'user/delete/2' => ['post', 'user/delete/2'],
            'user/delete' => ['post', 'user/delete'],
            'userGroup/search' => ['get', 'userGroup/search'],
            'userGroup/view/2' => ['get', 'userGroup/view/2'],
            'userGroup/delete/2' => ['post', 'userGroup/delete/2'],
            'userProfile/search' => ['get', 'userProfile/search'],
            'userProfile/view/2' => ['get', 'userProfile/view/2'],
            'userProfile/delete/2' => ['post', 'userProfile/delete/2'],
            'userSettingsManager/index' => ['get', 'userSettingsManager/index'],
            'userSettingsGeneral/save' => ['post', 'userSettingsGeneral/save'],
            'items/categories' => ['get', 'items/categories'],
            'items/clients' => ['get', 'items/clients'],
            'items/tags' => ['get', 'items/tags'],
            'items/accountsUser' => ['get', 'items/accountsUser'],
            'items/notifications' => ['get', 'items/notifications'],
        ];
    }

    #[Test]
    #[DataProvider('identityAndItemsRoutesProvider')]
    public function anonymousAndIncompleteSessionsAreBlockedAcrossIdentityAndItemsRoutes(
        string $method,
        string $route
    ): void {
        foreach ([false, true] as $loggedIn) {
            $this->sessionLoggedIn = $loggedIn;
            $this->sessionAuthCompleted = false;

            $userService = $this->createMock(UserService::class);
            $userService->expects(self::never())->method('updatePreferencesById');
            $userService->expects(self::never())->method('create');
            $userService->expects(self::never())->method('delete');

            $categoryService = $this->createMock(CategoryService::class);
            $categoryService->expects(self::never())->method('getAll');

            $result = $this->dispatchWeb($method, $route, [], [
                UserService::class => $userService,
                CategoryService::class => $categoryService,
            ]);

            self::assertSame('', $result['body']);
        }
    }

    #[Test]
    public function unprivilegedUserIsDeniedIdentityMutationsAndPermittedOnlySelfPasswordChange(): void
    {
        $this->sessionUser = $this->makeUserDto(25, false);
        $this->sessionProfile = new ProfileData();

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('delete');
        $userService->expects(self::never())->method('update');
        $userService->expects(self::once())
            ->method('updatePass')
            ->with(25, 'NewSecret123!');

        foreach (
            [
                ['post', 'user/saveCreate'],
                ['post', 'user/saveEdit/25'],
                ['post', 'user/delete/2'],
                ['post', 'user/editPass/2'],
                ['post', 'user/saveEditPass/2'],
                ['post', 'userGroup/delete/2'],
                ['post', 'userProfile/delete/2'],
            ] as [$method, $route]
        ) {
            $post = $route === 'user/saveEdit/25' ? ['name' => 'Updated'] : [];
            $res = $this->dispatchWeb($method, $route, $post, [
                UserService::class => $userService,
            ]);
            $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $json['status'] ?? null, $route);
            self::assertSame('You don\'t have permission to do this operation', $json['description'] ?? null, $route);
        }

        // Self password change (id === 25) is permitted by Acl::USER_EDIT_PASS even with blank ProfileData
        $selfPassRes = $this->dispatchWeb('post', 'user/saveEditPass/25', [
            'password' => 'NewSecret123!',
            'password_repeat' => 'NewSecret123!',
        ], [
            UserService::class => $userService,
        ]);
        $selfPassJson = json_decode($selfPassRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $selfPassJson['status'] ?? null);
        self::assertSame('Password updated', $selfPassJson['description'] ?? null);
    }

    #[Test]
    public function userDeleteControllerBypassesSelfDeleteCheckAndAllowsEmptyBatch(): void
    {
        $this->sessionUser = $this->makeUserDto(25, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        $userService = $this->createMock(UserService::class);
        $userService->method('getById')->willReturn(new User(['id' => 25, 'userProfileId' => 1, 'userGroupId' => 1]));
        $userService->expects(self::once())->method('delete')->with(25);
        $userService->expects(self::once())->method('deleteByIdBatch')->with([])->willReturn(0);

        $customFieldData = $this->createStub(CustomFieldDataService::class);

        $selfDeleteRes = $this->dispatchWeb('post', 'user/delete/25', [], [
            UserService::class => $userService,
            CustomFieldDataService::class => $customFieldData,
        ]);
        $selfDeleteJson = json_decode($selfDeleteRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $selfDeleteJson['status'] ?? null);
        self::assertSame('User deleted', $selfDeleteJson['description'] ?? null);

        $emptyBatchRes = $this->dispatchWeb('post', 'user/delete', [], [
            UserService::class => $userService,
            CustomFieldDataService::class => $customFieldData,
        ]);
        $emptyBatchJson = json_decode($emptyBatchRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $emptyBatchJson['status'] ?? null);
        self::assertSame('Users deleted', $emptyBatchJson['description'] ?? null);
    }

    #[Test]
    public function nonAdminUserManagerCannotCreateOrPromoteAdministrators(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false); // isAdminApp=false
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        /** @var User|null $createdModel */
        $createdModel = null;
        /** @var User|null $updatedModel */
        $updatedModel = null;

        $userService = $this->createMock(UserService::class);
        $userService->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1]));
        $userService->expects(self::never())
            ->method('create')
            ->willReturnCallback(static function (User $user) use (&$createdModel): int {
                $createdModel = $user;

                return 101;
            });
        $userService->expects(self::never())
            ->method('update')
            ->willReturnCallback(static function (User $user) use (&$updatedModel): int {
                $updatedModel = $user;

                return 1;
            });

        $createRes = $this->dispatchWeb('post', 'user/saveCreate', [
            'isLdap' => '1',
            // name, login, email intentionally omitted — UserForm skips them when isLdap=1
            'usergroup_id' => '1',
            'userprofile_id' => '1',
            'adminapp_enabled' => '1',
            'adminacc_enabled' => '1',
            'password' => 'SecretPass1!',
            'password_repeat' => 'SecretPass1!',
        ], [
            UserService::class => $userService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);

        $createJson = json_decode($createRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $createJson['status'] ?? null);
        self::assertNull($createdModel);

        $editRes = $this->dispatchWeb('post', 'user/saveEdit/30', [
            'name' => 'Escalated User',
            'login' => 'user_30',
            'email' => 'user30@example.com',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
            'adminapp_enabled' => '1',
            'adminacc_enabled' => '1',
        ], [
            UserService::class => $userService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);
        $editJson = json_decode($editRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $editJson['status'] ?? null);
        self::assertNull($updatedModel);
    }

    #[Test]
    public function nonAdminUserManagerCannotChangeAdministratorsPassword(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $userService = $this->createMock(UserService::class);
        $userService->method('getById')->willReturnCallback(static fn(int $id): User => new User(['id' => $id, 'userProfileId' => 1, 'isAdminApp' => $id === 1]));
        $userService->expects(self::never())->method('updatePass');

        $response = $this->dispatchWeb('post', 'user/saveEditPass/1', [
            'password' => 'SyntheticPass1!',
            'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $userService]);

        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $json['status'] ?? null);
    }

    #[Test]
    public function userManagerCannotChangeAccountAdministratorsPassword(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminAcc' => $id === 31,
        ]));
        $users->expects(self::never())->method('updatePass');
        $response = $this->dispatchWeb('post', 'user/saveEditPass/31', [
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function nonAdminUserManagerCanCreateOrdinaryUser(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $this->configOverrides['getLocalUserDefaultGroup'] = 1;
        $this->configOverrides['getLocalUserDefaultProfile'] = 1;
        $service = $this->createMock(UserService::class);
        $service->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $service->expects(self::once())->method('create')->willReturn(101);
        $response = $this->dispatchWeb('post', 'user/saveCreate', [
            'name' => 'Ordinary User', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '1',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $service, CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCannotAssignProfileWithExtraPermissions(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $users->expects(self::never())->method('create');
        $users->expects(self::never())->method('update');
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile => (new UserProfile())->dehydrate(
            $id === 1 ? $this->sessionProfile : (new ProfileData())->setConfigGeneral(true)
        ));
        $dependencies = [UserService::class => $users, UserProfileService::class => $profiles];
        $payload = [
            'name' => 'Ordinary', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '2',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ];
        foreach (['user/saveCreate', 'user/saveEdit/30'] as $route) {
            $response = $this->dispatchWeb('post', $route, $payload, $dependencies);
            self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function userManagerCannotCreateUserWithUnconfiguredGroup(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $users->expects(self::never())->method('create');
        $response = $this->dispatchWeb('post', 'user/saveCreate', [
            'name' => 'Ordinary', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '2', 'userprofile_id' => '1',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCanResetPasswordOfUserWithAdditionalGroupMembership(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1,
        ]));
        $users->expects(self::once())->method('updatePass');
        $groups = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $groups->method('getGroupsForUser')->willReturnCallback(static fn(int $id): array => $id === 31
            ? [new \SP\Domain\User\Models\UserToUserGroup(['userId' => 31, 'userGroupId' => 2])] : []);
        $response = $this->dispatchWeb('post', 'user/saveEditPass/31', [
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $groups]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCannotDeleteProtectedGroupInBatchOrIndividually(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminApp' => $id === 1,
        ]));
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturnCallback(static fn(int $id): array => $id === 2 ? [1] : []);
        $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groups->expects(self::never())->method('delete');
        $groups->expects(self::never())->method('deleteByIdBatch');
        $dependencies = [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groups];
        $single = $this->dispatchWeb('post', 'userGroup/delete/2', [], $dependencies);
        self::assertSame('ERROR', json_decode($single['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        $batch = $this->dispatchWeb('post', 'userGroup/delete', ['items' => [1, 2]], $dependencies);
        self::assertSame('ERROR', json_decode($batch['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCannotDeleteOwnGroupWithAdministratorMember(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminAcc' => $id === 1,
        ]));
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturn([1]);
        $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groups->expects(self::never())->method('delete');
        $response = $this->dispatchWeb('post', 'userGroup/delete/1', [], [
            UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groups,
        ]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCannotAddAdministratorToNewGroup(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminApp' => $id === 1,
        ]));
        $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groups->expects(self::never())->method('create');
        $response = $this->dispatchWeb('post', 'userGroup/saveCreate', [
            'name' => 'New group', 'users' => [1],
        ], [UserService::class => $users, \SP\Domain\User\Ports\UserGroupService::class => $groups]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCannotAlterProfileAssignedToAdministrator(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'isAdminApp' => $id === 1,
        ]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate($this->sessionProfile));
        $profiles->method('getUsersForProfile')->willReturn([(object)['id' => 1]]);
        $profiles->expects(self::never())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Managed',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCanRenameAdministratorProfileWithoutChangingPermissions(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminApp' => $id === 1,
        ]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate($this->sessionProfile));
        $profiles->method('getUsersForProfile')->willReturn([(object)['id' => 1]]);
        $profiles->expects(self::once())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Renamed', 'profile_profiles' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCanEditProfileAssignedToOrdinaryUserWithDatabaseShapedRows(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1,
        ]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate($this->sessionProfile));
        $profiles->method('getUsersForProfile')->willReturn([(object)['id' => 31, 'login' => 'ordinary']]);
        $profiles->expects(self::once())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Managed', 'profile_profiles' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCanRetainExistingPermissionTheyDoNotHold(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => $id === 30 ? 1 : 2, 'userGroupId' => $id === 30 ? 1 : 2,
        ]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile => (new UserProfile())->dehydrate(
            $id === 1 ? $this->sessionProfile : (new ProfileData())->setConfigGeneral(true)
        ));
        $profiles->method('getUsersForProfile')->willReturn([(object)['id' => 31]]);
        $profiles->expects(self::once())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/2', [
            'profile_name' => 'Managed', 'profile_config' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCannotAddUnheldPermissionToAssignedProfile(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => $id === 30 ? 1 : 2, 'userGroupId' => 1,
        ]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile => (new UserProfile())->dehydrate(
            $id === 1 ? $this->sessionProfile : (new ProfileData())->setConfigGeneral(true)
        ));
        $profiles->method('getUsersForProfile')->willReturn([(object)['id' => 31]]);
        $profiles->expects(self::never())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/2', [
            'profile_name' => 'Managed', 'profile_config' => '1', 'profile_configback' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCanRenameReferencedGroupWithoutChangingMembers(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturn([31]);
        $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groups->method('getUsage')->willReturn([(object)['ref' => 'AccountHistory']]);
        $groups->expects(self::once())->method('update');
        $response = $this->dispatchWeb('post', 'userGroup/saveEdit/55', [
            'name' => 'Renamed', 'users' => [31],
        ], [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groups,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCannotRemoveAdministratorFromGroup(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminApp' => $id === 1,
        ]));
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturn([1]);
        $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groups->expects(self::never())->method('update');
        $response = $this->dispatchWeb('post', 'userGroup/saveEdit/55', [
            'name' => 'Managed', 'users' => [],
        ], [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groups]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function groupManagerCanCreateEditAndDeleteUnreferencedGroup(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1,
        ]));
        $storedMembers = [];
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturnCallback(static function () use (&$storedMembers): array {
            return $storedMembers;
        });
        $members->method('getGroupsForUser')->willReturnCallback(static function (int $userId) use (&$storedMembers): array {
            return in_array($userId, $storedMembers, true)
                ? [new \SP\Domain\User\Models\UserToUserGroup(['userId' => $userId, 'userGroupId' => 55])]
                : [];
        });
        $groupService = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groupService->method('getUsageTypesForUpdate')->willReturnCallback(static function () use (&$storedMembers): array {
            return $storedMembers === [] ? [] : ['UserGroup'];
        });
        $groupService->expects(self::once())->method('create')->willReturn(55);
        $groupService->expects(self::once())->method('update')->willReturnCallback(
            static function (\SP\Domain\User\Models\UserGroup $group) use (&$storedMembers): void {
                $storedMembers = array_map('intval', $group->getUsers() ?? []);
            }
        );
        $groupService->expects(self::once())->method('delete')->with(55)->willReturnCallback(
            static function () use (&$storedMembers): void { $storedMembers = []; }
        );
        $dependencies = [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groupService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)];
        foreach ([['userGroup/saveCreate', ['name' => 'New']],
                  ['userGroup/saveEdit/55', ['name' => 'Updated', 'users' => [31]]],
                  ['userGroup/delete/55', []]] as [$route, $payload]) {
            $response = $this->dispatchWeb('post', $route, $payload, $dependencies);
            self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function groupManagerCanKeepMemberWithUnrelatedSecondaryGroupAndDeleteGroup(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => 1, 'userGroupId' => 1,
        ]));
        $members = $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class);
        $members->method('getUsersByGroupId')->willReturn([31]);
        $members->method('getGroupsForUser')->willReturnCallback(static fn(int $id): array => $id === 31
            ? [new \SP\Domain\User\Models\UserToUserGroup(['userId' => 31, 'userGroupId' => 55]),
               new \SP\Domain\User\Models\UserToUserGroup(['userId' => 31, 'userGroupId' => 77])]
            : []);
        $groupService = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
        $groupService->method('getUsageTypesForUpdate')->willReturn(['UserGroup']);
        $groupService->expects(self::once())->method('update');
        $groupService->expects(self::once())->method('delete');
        $dependencies = [UserService::class => $users, \SP\Domain\User\Ports\UserToUserGroupService::class => $members,
            \SP\Domain\User\Ports\UserGroupService::class => $groupService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)];
        foreach ([['userGroup/saveEdit/55', ['name' => 'Updated', 'users' => [31]]],
                  ['userGroup/delete/55', []]] as [$route, $payload]) {
            $response = $this->dispatchWeb('post', $route, $payload, $dependencies);
            self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function groupManagerCannotDeleteGroupWithProtectedReferences(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        foreach (['User', 'Account', 'AccountToUserGroup', 'ItemPreset', 'AccountHistory'] as $reference) {
            $groups = $this->createMock(\SP\Domain\User\Ports\UserGroupService::class);
            $groups->method('getUsageTypesForUpdate')->willReturn([$reference]);
            $groups->expects(self::never())->method('delete');
            $response = $this->dispatchWeb('post', 'userGroup/delete/55', [], [
                UserService::class => $users,
                \SP\Domain\User\Ports\UserGroupService::class => $groups,
            ]);
            self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function profileManagerCannotGrantPermissionsTheyDoNotHold(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate($this->sessionProfile));
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $profiles->expects(self::never())->method('create');
        $profiles->expects(self::never())->method('update');
        foreach (['userProfile/saveCreate', 'userProfile/saveEdit/1'] as $route) {
            $response = $this->dispatchWeb('post', $route, [
                'profile_name' => 'Managed', 'profile_config' => '1',
            ], [UserProfileService::class => $profiles, UserService::class => $users]);
            self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function revokedProfileManagerCannotGrantUsingStaleSession(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true)->setAccView(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 2, 'isAdminApp' => false]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate(new ProfileData()));
        $profiles->expects(self::never())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Managed', 'profile_accview' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCannotGrantRevokedPermissionWhileStillManager(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true)->setAccView(true);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 2]));
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate((new ProfileData())->setMgmProfiles(true)));
        $profiles->expects(self::never())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Managed', 'profile_accview' => '1',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function revokedUserManagerCannotCreateUserUsingStaleSession(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 2]));
        $users->expects(self::never())->method('create');
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate(new ProfileData()));
        $response = $this->dispatchWeb('post', 'user/saveCreate', [
            'name' => 'Ordinary', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '1',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function revokedAdministratorCannotGrantAdministratorUsingStaleSession(): void
    {
        $this->sessionUser = $this->makeUserDto(30, true);
        $this->sessionProfile = new ProfileData();
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 2, 'isAdminApp' => false]));
        $users->expects(self::never())->method('create');
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate((new ProfileData())->setMgmUsers(true)));
        $response = $this->dispatchWeb('post', 'user/saveCreate', [
            'name' => 'New Admin', 'login' => 'newadmin', 'email' => 'admin@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '1', 'adminapp_enabled' => '1',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('ERROR', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function profileManagerCanCreateAndEditProfilesWithinTheirPermissions(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true)->setAccView(true);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate($this->sessionProfile));
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1]));
        $profiles->expects(self::once())->method('create')->willReturn(12);
        $profiles->expects(self::once())->method('update');
        $dependencies = [UserProfileService::class => $profiles, UserService::class => $users,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)];
        foreach (['userProfile/saveCreate', 'userProfile/saveEdit/1'] as $route) {
            $response = $this->dispatchWeb('post', $route, [
                'profile_name' => 'Managed', 'profile_accview' => '1',
            ], $dependencies);
            self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        }
    }

    #[Test]
    public function applicationAdminCanGrantPermissionsOutsideTheirProfile(): void
    {
        $this->sessionUser = $this->makeUserDto(1, true);
        $this->sessionProfile = new ProfileData();
        $profiles = $this->createMock(UserProfileService::class);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 1, 'isAdminApp' => true]));
        $profiles->expects(self::once())->method('update');
        $response = $this->dispatchWeb('post', 'userProfile/saveEdit/1', [
            'profile_name' => 'Managed', 'profile_config' => '1',
        ], [UserProfileService::class => $profiles, UserService::class => $users,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCanChangePasswordOfOrdinaryUserWithMorePrivileges(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => $id === 30 ? 1 : 2, 'userGroupId' => $id === 30 ? 1 : 2,
        ]));
        $users->expects(self::once())->method('updatePass');
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate((new ProfileData())->setMgmUsers(true)));
        $response = $this->dispatchWeb('post', 'user/saveEditPass/31', [
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCanAssignProfileWithSubsetOfPermissions(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true)->setMgmGroups(true)->setMgmProfiles(true)->setAccView(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturn(new User(['id' => 30, 'userProfileId' => 1, 'userGroupId' => 1]));
        $users->expects(self::once())->method('create')->willReturn(101);
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile => (new UserProfile())->dehydrate($id === 1 ? $this->sessionProfile : (new ProfileData())->setAccView(true)));
        $response = $this->dispatchWeb('post', 'user/saveCreate', [
            'name' => 'Ordinary', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '2',
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $users, UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function userEditFormReflectsTheStoredRole(bool $sessionAdmin, bool $currentAdmin): void
    {
        $this->sessionUser = $this->makeUserDto(1, $sessionAdmin);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => match ($id) {
            1 => new User(['id' => 1, 'isAdminApp' => $currentAdmin, 'userProfileId' => 3]),
            30 => new User(['id' => 30, 'name' => 'Example', 'login' => 'example', 'email' => 'example@example.test']),
        });

        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate((new ProfileData())->setMgmUsers(true)));
        $response = $this->dispatchWeb('get', 'user/edit/30', [], [
            UserService::class => $users,
            UserGroupService::class => $this->createStub(UserGroupService::class),
            UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $body['status']);
        self::assertStringContainsString('name="name"', $body['data']['html']);
        self::assertStringContainsString('name="email"', $body['data']['html']);
        self::assertSame($currentAdmin, str_contains($body['data']['html'], 'name="adminapp_enabled"'));
    }

    #[Test]
    public function userManagerCanSubmitFullEditWithoutChangingExistingAuthority(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => new User([
            'id' => $id, 'userProfileId' => $id === 30 ? 1 : 2, 'userGroupId' => $id === 30 ? 1 : 2,
        ]));
        $users->expects(self::once())->method('update')->with(self::callback(
            static fn(User $user): bool => $user->getId() === 31
                && $user->getName() === 'Ordinary'
                && $user->getNotes() === 'Updated notes'
        ), false, null);
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile => (new UserProfile())->dehydrate(
            $id === 1 ? $this->sessionProfile : (new ProfileData())->setConfigGeneral(true)
        ));
        $response = $this->dispatchWeb('post', 'user/saveEdit/31', [
            'name' => 'Ordinary', 'notes' => 'Updated notes', 'login' => 'ordinary',
            'email' => 'ordinary@example.test', 'usergroup_id' => '2', 'userprofile_id' => '2',
        ], [UserService::class => $users, UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)]);
        self::assertSame('OK', json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    #[TestWith([false, true, 'ERROR'])]
    #[TestWith([true, false, 'ERROR'])]
    #[TestWith([true, true, 'OK'])]
    public function delegatedReassignmentRequiresBothManagementPermissions(
        bool $canManageGroups,
        bool $canManageProfiles,
        string $expectedStatus
    ): void {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true)
            ->setMgmGroups($canManageGroups)->setMgmProfiles($canManageProfiles)->setAccView(true);

        $users = $this->createMock(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User =>
            new User(['id' => $id, 'userProfileId' => 1, 'userGroupId' => 1]));
        $users->expects($expectedStatus === 'OK' ? self::once() : self::never())
            ->method('update')->with(self::callback(static fn(User $user): bool =>
                $user->getUserGroupId() === 2 && $user->getUserProfileId() === 2));
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturnCallback(fn(int $id): UserProfile =>
            (new UserProfile())->dehydrate($id === 1 ? $this->sessionProfile : (new ProfileData())->setAccView(true)));

        $response = $this->dispatchWeb('post', 'user/saveEdit/31', [
            'name' => 'Ordinary', 'login' => 'ordinary', 'email' => 'ordinary@example.test',
            'usergroup_id' => '2', 'userprofile_id' => '2',
        ], [UserService::class => $users, UserProfileService::class => $profiles]);

        self::assertSame($expectedStatus, json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCanEditAndChangePasswordOfOrdinaryUser(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $service = $this->createMock(UserService::class);
        $service->method('getById')->willReturn(new User(['id' => 31, 'userProfileId' => 1, 'userGroupId' => 1, 'isAdminApp' => false, 'isAdminAcc' => false]));
        $service->expects(self::once())->method('update')->with(self::isInstanceOf(User::class), true, 30);
        $service->expects(self::once())->method('updatePass');
        $dependencies = [UserService::class => $service, CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)];
        $edit = $this->dispatchWeb('post', 'user/saveEdit/31', [
            'name' => 'Ordinary',
        ], $dependencies);
        self::assertSame('OK', json_decode($edit['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        $password = $this->dispatchWeb('post', 'user/saveEditPass/31', [
            'password' => 'SyntheticPass1!', 'password_repeat' => 'SyntheticPass1!',
        ], $dependencies);
        self::assertSame('OK', json_decode($password['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function userManagerCannotEditOrDeleteAdministratorIncludingInBatch(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $service = $this->createMock(UserService::class);
        $service->method('getById')->willReturnCallback(static fn(int $id): User =>
            new User(['id' => $id, 'userProfileId' => 1, 'isAdminApp' => $id === 1, 'isAdminAcc' => false]));
        $service->expects(self::never())->method('update');
        $service->expects(self::never())->method('delete');
        $service->expects(self::never())->method('deleteByIdBatch');
        $dependencies = [UserService::class => $service, CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class)];
        $edit = $this->dispatchWeb('post', 'user/saveEdit/1', [
            'name' => 'Admin', 'login' => 'admin', 'email' => 'admin@example.test',
            'usergroup_id' => '1', 'userprofile_id' => '1',
        ], $dependencies);
        self::assertSame('ERROR', json_decode($edit['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        $single = $this->dispatchWeb('post', 'user/delete/1', [], $dependencies);
        self::assertSame('ERROR', json_decode($single['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
        $batch = $this->dispatchWeb('post', 'user/delete', ['items' => [31, 1]], $dependencies);
        self::assertSame('ERROR', json_decode($batch['body'], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    public function nonAdminCanChangeOwnPassword(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $this->sessionProfile = new ProfileData();
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('updatePass');

        $response = $this->dispatchWeb('post', 'user/saveEditPass/30', [
            'password' => 'SyntheticPass1!',
            'password_repeat' => 'SyntheticPass1!',
        ], [UserService::class => $userService]);

        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status'] ?? null);
    }

    #[Test]
    public function demoAndFailedUserEditsReturnErrors(): void
    {
        $this->sessionUser = $this->makeUserDto(1, true);
        $userService = $this->createStub(UserService::class);
        $userService->method('getById')->willReturn(new User(['id' => 1, 'isAdminApp' => true]));

        $this->configOverrides['isDemoEnabled'] = true;
        $demoEditRes = $this->dispatchWeb('post', 'user/saveEdit/2', [
            'name' => 'Demo User',
            'login' => 'demo',
            'email' => 'demo@example.com',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
        ], [
            UserService::class => $userService,
        ]);
        self::assertSame(200, $demoEditRes['code']);
        $demo = json_decode($demoEditRes['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $demo['status']);
        self::assertSame('Ey, this is a DEMO!!', $demo['description']);

        $this->configOverrides['isDemoEnabled'] = false;
        $throwingService = $this->createStub(UserService::class);
        $throwingService->method('getById')->willReturn(new User(['id' => 1, 'isAdminApp' => true]));
        $throwingService->method('update')->willThrowException(new RuntimeException('boom'));
        $runtimeErrRes = $this->dispatchWeb('post', 'user/saveEdit/30', [
            'name' => 'Normal User',
            'login' => 'normal',
            'email' => 'normal@example.com',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
        ], [
            UserService::class => $throwingService,
        ]);
        self::assertSame(200, $runtimeErrRes['code']);
        self::assertSame(
            '{"status":"ERROR","description":"Internal error","data":null}',
            $runtimeErrRes['body']
        );
    }

    #[Test]
    public function userSettingsGeneralAcceptsUnvalidatedThemeLangAndNonPositiveResultsPerPage(): void
    {
        $this->sessionUser = $this->makeUserDto(42, false);
        $this->sessionProfile = new ProfileData();

        /** @var UserPreferences|null $capturedPrefs */
        $capturedPrefs = null;
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
            ->method('updatePreferencesById')
            ->with(
                42,
                self::callback(static function (UserPreferences $prefs) use (&$capturedPrefs): bool {
                    $capturedPrefs = $prefs;

                    return true;
                })
            );

        $res = $this->dispatchWeb('post', 'userSettingsGeneral/save', [
            'usertheme' => '../../nonexistent-theme',
            'userlang' => 'xx_INVALID',
            'resultsperpage' => '-5',
        ], [
            UserService::class => $userService,
        ]);

        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status'] ?? null);
        self::assertSame('Preferences updated', $json['description'] ?? null);
        self::assertNotNull($capturedPrefs);
        self::assertSame('../../nonexistent-theme', $capturedPrefs->getTheme());
        self::assertSame('xx_INVALID', $capturedPrefs->getLang());
        self::assertSame(-5, $capturedPrefs->getResultsPerPage());
    }

    #[Test]
    public function itemsEndpointsLackAclChecksOnActiveSessionAndRejectExpiredSessions(): void
    {
        $this->sessionUser = $this->makeUserDto(50, false);
        $this->sessionProfile = new ProfileData(); // zero permissions
        $this->sessionLastActivity = time();
        $this->sessionTimeout = 10;

        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::once())->method('getAll')->willReturn([]);

        $clientService = $this->createMock(ClientService::class);
        $clientService->expects(self::once())->method('getAllForUser')->willReturn([]);

        $tagService = $this->createMock(TagService::class);
        $tagService->expects(self::once())->method('getAll')->willReturn([]);

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::once())->method('getForUser')->willReturn([]);

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects(self::once())->method('getAllActiveForCurrentUser')->willReturn([]);

        $overrides = [
            CategoryService::class => $categoryService,
            ClientService::class => $clientService,
            TagService::class => $tagService,
            AccountService::class => $accountService,
            NotificationService::class => $notificationService,
        ];

        self::assertSame(200, $this->dispatchWeb('get', 'items/categories', [], $overrides)['code']);
        self::assertSame(200, $this->dispatchWeb('get', 'items/clients', [], $overrides)['code']);
        self::assertSame(200, $this->dispatchWeb('get', 'items/tags', [], $overrides)['code']);

        $accountsRes = $this->dispatchWeb('get', 'items/accountsUser', [], $overrides);
        $accountsJson = json_decode($accountsRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $accountsJson['status'] ?? null);
        self::assertSame([], $accountsJson['data'] ?? null);

        self::assertSame(200, $this->dispatchWeb('get', 'items/notifications', [], $overrides)['code']);

        // Expired session under NO_SESSION_ACTIVITY still triggers restart() and is rejected before service calls.
        $this->sessionLastActivity = 1;

        $expiredCategoryService = $this->createMock(CategoryService::class);
        $expiredCategoryService->expects(self::never())->method('getAll');

        $expiredClientService = $this->createMock(ClientService::class);
        $expiredClientService->expects(self::never())->method('getAllForUser');

        $expiredTagService = $this->createMock(TagService::class);
        $expiredTagService->expects(self::never())->method('getAll');

        $expiredAccountService = $this->createMock(AccountService::class);
        $expiredAccountService->expects(self::never())->method('getForUser');

        $expiredNotificationService = $this->createMock(NotificationService::class);
        $expiredNotificationService->expects(self::never())->method('getAllActiveForCurrentUser');

        $expiredOverrides = [
            CategoryService::class => $expiredCategoryService,
            ClientService::class => $expiredClientService,
            TagService::class => $expiredTagService,
            AccountService::class => $expiredAccountService,
            NotificationService::class => $expiredNotificationService,
        ];

        foreach ([
            'items/categories',
            'items/clients',
            'items/tags',
            'items/accountsUser',
            'items/notifications',
        ] as $route) {
            $expiredRes = $this->dispatchWeb('get', $route, [], $expiredOverrides);
            self::assertSame(302, $expiredRes['code'], $route);
            self::assertSame('', $expiredRes['body'], $route);
        }
    }

    #[Test]
    public function accessManagerAndUserSettingsManagerReturnOkWithNoPermissionsAndRenderEmptyContainer(): void
    {
        $this->sessionUser = $this->makeUserDto(50, false);
        $this->sessionProfile = new ProfileData();

        $accessRes = $this->dispatchWeb('get', 'accessManager/index');
        self::assertSame(200, $accessRes['code']);
        self::assertStringNotContainsString('tblUsers', $accessRes['body']);
        self::assertStringNotContainsString('tblUserGroups', $accessRes['body']);
        self::assertStringNotContainsString('tblUserProfiles', $accessRes['body']);

        $settingsRes = $this->dispatchWeb('get', 'userSettingsManager/index', [], [
            UserService::class => $this->createStub(UserService::class),
        ]);
        self::assertSame(200, $settingsRes['code']);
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
     * @return array{body: string, code: int}
     */
    private function dispatchWeb(string $method, string $route, array $post = [], array $overrides = []): array
    {
        $request = IntegrationTestCase::buildRequest($method, 'index.php', ['r' => $route], $post);

        $user = $this->sessionUser ?? $this->makeUserDto(1, false);
        $profile = $this->sessionProfile ?? new ProfileData();
        $loggedIn = $this->sessionLoggedIn;
        $authCompleted = $this->sessionAuthCompleted;
        $lastActivity = $this->sessionLastActivity;
        $sessionTimeout = $this->sessionTimeout;

        $sessionStub = $this->createStub(SessionContext::class);
        $sessionStub->method('isLoggedIn')->willReturnCallback(static function () use (&$loggedIn): bool {
            return $loggedIn;
        });
        $sessionStub->method('getAuthCompleted')->willReturnCallback(static function () use (&$authCompleted): bool {
            return $authCompleted;
        });
        $sessionStub->method('getUserData')->willReturn($user);
        $sessionStub->method('getUserProfile')->willReturn($profile);
        $sessionStub->method('getLocale')->willReturn('en_US');
        $sessionStub->method('getCSRF')->willReturn(null);
        $sessionStub->method('getLastActivity')->willReturnCallback(static function () use (&$lastActivity): int {
            return $lastActivity;
        });
        $sessionStub->method('getSessionTimeout')->willReturn($sessionTimeout);
        $sessionStub->method('restart')->willReturnCallback(
            static function () use (&$loggedIn, &$authCompleted, &$lastActivity): void {
                $loggedIn = false;
                $authCompleted = false;
                $lastActivity = 0;
            }
        );

        $profileService = $this->createStub(UserProfileService::class);
        $profileService->method('getById')->willReturn((new UserProfile())->dehydrate($profile));

        $baseOverrides = [
            UserProfileService::class => $profileService,
            \SP\Domain\User\Ports\UserToUserGroupService::class => $this->createStub(\SP\Domain\User\Ports\UserToUserGroupService::class),
            Context::class => $sessionStub,
            SessionContext::class => $sessionStub,
            AclInterface::class => factory(
                static fn(ContainerInterface $c): Acl => new Acl(
                    $c->get(Context::class),
                    $c->get(EventDispatcherInterface::class),
                    $c->get(ActionsInterface::class)
                )
            ),
            'paths' => decorate(static function (array $paths): array {
                $paths[] = [
                    Path::VIEW,
                    FileSystem::buildPath(REAL_APP_ROOT, 'app', 'modules', 'web', 'themes'),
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
