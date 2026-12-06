<?php
/*
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

declare(strict_types=1);

namespace SP\Tests\Domain\User\Services;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserGroupService;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Domain\User\Ports\UserToUserGroupService;
use SP\Domain\User\Services\UserManagementAuthorization;

#[CoversClass(UserManagementAuthorization::class)]
#[Group('unitary')]
final class UserManagementAuthorizationTest extends TestCase
{
    #[Test]
    public function applicationAdministratorsCanManageIdentityRecords(): void
    {
        $authorization = $this->authorization(actorFields: ['isAdminApp' => true]);
        $administrator = new User(['id' => 3, 'isAdminApp' => true]);
        $profile = $this->profile(2, (new ProfileData())->setMgmProfiles(true));
        $group = new UserGroup(['id' => 2, 'users' => [3]]);

        self::assertTrue($authorization->canGrant($administrator));
        self::assertTrue($authorization->canManage(3));
        self::assertTrue($authorization->canUpdate($administrator));
        self::assertTrue($authorization->canDeleteProfile());
        self::assertTrue($authorization->canEditProfile($profile));
        self::assertTrue($authorization->canGrantProfile($profile));
        self::assertTrue($authorization->canCreateGroup($group));
        self::assertTrue($authorization->canEditGroup($group));
        self::assertTrue($authorization->canDeleteGroup(2));
    }

    #[Test]
    #[TestWith([null, []])]
    #[TestWith([1, ['isDisabled' => true]])]
    #[TestWith([1, ['userProfileId' => null]])]
    public function absentDisabledOrUnassignedActorsCannotManageIdentities(?int $actorId, array $actorFields): void
    {
        $authorization = $this->authorization(
            actorProfile: (new ProfileData())->setMgmUsers(true)->setMgmGroups(true)->setMgmProfiles(true),
            actorId: $actorId,
            actorFields: $actorFields
        );
        $profile = $this->profile(2, new ProfileData());
        $group = new UserGroup(['id' => 2]);

        self::assertFalse($authorization->canGrant(new User(['userGroupId' => 1, 'userProfileId' => 2])));
        self::assertFalse($authorization->canManage(2));
        self::assertFalse($authorization->canUpdate(new User(['id' => 2, 'userGroupId' => 1, 'userProfileId' => 2])));
        self::assertFalse($authorization->canDeleteProfile());
        self::assertFalse($authorization->canEditProfile($profile));
        self::assertFalse($authorization->canGrantProfile($profile));
        self::assertFalse($authorization->canCreateGroup($group));
        self::assertFalse($authorization->canEditGroup($group));
        self::assertFalse($authorization->canDeleteGroup(2));
    }

    #[Test]
    public function userManagersCanProvisionOrdinaryUsersWithOnboardingDefaults(): void
    {
        $authorization = $this->authorization(actorProfile: (new ProfileData())->setMgmUsers(true));
        $defaults = ['userGroupId' => 1, 'userProfileId' => 2];

        self::assertTrue($authorization->canGrant(new User($defaults)));
        self::assertFalse($authorization->canGrant(new User(['userGroupId' => 2] + $defaults)));
        self::assertFalse($authorization->canGrant(new User(['userProfileId' => 3] + $defaults)));
        self::assertFalse($authorization->canGrant(new User(['isAdminAcc' => true] + $defaults)));
    }

    #[Test]
    public function userManagersCanUpdateOrdinaryUsersAndKeepTheirExistingAssignments(): void
    {
        $authorization = $this->authorization(actorProfile: (new ProfileData())->setMgmUsers(true));
        $current = ['id' => 2, 'userGroupId' => 1, 'userProfileId' => 2];

        self::assertTrue($authorization->canManage(2));
        self::assertTrue($authorization->canUpdate(new User(['name' => 'Updated User'] + $current)));
        self::assertFalse($authorization->canUpdate(new User(['userGroupId' => 2] + $current)));
        self::assertFalse($authorization->canUpdate(new User(['userProfileId' => 3] + $current)));
        self::assertFalse($authorization->canManage(3));
        self::assertFalse($authorization->canUpdate(new User(['id' => 3] + $current)));
    }

    #[Test]
    public function reassignmentRequiresTheRelevantManagementAndProfilePermissions(): void
    {
        $manager = (new ProfileData())->setMgmUsers(true)->setMgmGroups(true)->setMgmProfiles(true)->setAccView(true);
        $authorization = $this->authorization(actorProfile: $manager, profiles: [
            3 => $this->profile(3, (new ProfileData())->setAccView(true)),
            4 => $this->profile(4, (new ProfileData())->setConfigGeneral(true)),
            5 => new UserProfile(['id' => 5]),
        ]);
        $assignment = ['id' => 2, 'userGroupId' => 2, 'userProfileId' => 3];

        self::assertTrue($authorization->canGrant(new User($assignment)));
        self::assertTrue($authorization->canUpdate(new User($assignment)));
        self::assertFalse($authorization->canUpdate(new User(['userProfileId' => 4] + $assignment)));
        self::assertFalse($authorization->canUpdate(new User(['userProfileId' => 5] + $assignment)));
        self::assertFalse($authorization->canUpdate(new User(['userProfileId' => null] + $assignment)));
    }

    #[Test]
    public function passwordChangesRequireAnEnabledOwnerOrAuthorityOverTheTarget(): void
    {
        self::assertTrue($this->authorization()->canChangePassword(1));
        self::assertFalse($this->authorization(actorFields: ['isDisabled' => true])->canChangePassword(1));
        self::assertFalse($this->authorization()->canChangePassword(2));

        $manager = $this->authorization(actorProfile: (new ProfileData())->setMgmUsers(true));
        self::assertTrue($manager->canChangePassword(2));
        self::assertFalse($manager->canChangePassword(3));
    }

    #[Test]
    public function groupManagersCanChangeOrdinaryMembershipsAndRenameGroups(): void
    {
        $authorization = $this->authorization(
            actorProfile: (new ProfileData())->setMgmGroups(true),
            groupMembers: [2 => [3]]
        );

        self::assertTrue($authorization->canEditGroup(new UserGroup(['id' => 2, 'name' => 'Renamed'])));
        self::assertTrue($authorization->canEditGroup(new UserGroup(['id' => 2, 'users' => [2, 3]])));
        self::assertFalse($authorization->canEditGroup(new UserGroup(['id' => 2, 'users' => [2]])));
        self::assertTrue($authorization->canCreateGroup(new UserGroup(['users' => [2]])));
        self::assertFalse($authorization->canCreateGroup(new UserGroup(['users' => [3]])));
        self::assertFalse($authorization->canCreateGroup(new UserGroup(['users' => [0]])));
    }

    #[Test]
    public function groupDeletionHonorsReferencesAndAdministratorMemberships(): void
    {
        $authorization = $this->authorization(
            actorProfile: (new ProfileData())->setMgmGroups(true),
            groupMembers: [2 => [2], 3 => [2], 4 => [3]],
            groupReferences: [2 => ['UserGroup'], 3 => ['Account']]
        );

        self::assertTrue($authorization->canDeleteGroup(2));
        self::assertFalse($authorization->canDeleteGroup(3));
        self::assertFalse($authorization->canDeleteGroup(4));
    }

    #[Test]
    public function profileManagersCanRenameProfilesButCannotChangeAdministratorPermissions(): void
    {
        $authorization = $this->authorization(
            actorProfile: (new ProfileData())->setMgmProfiles(true)->setAccView(true),
            profiles: [3 => new UserProfile(['id' => 3])],
            profileMembers: [2 => [new UserDto(id: 3)]]
        );

        self::assertTrue($authorization->canDeleteProfile());
        self::assertTrue($authorization->canEditProfile($this->profile(2, new ProfileData())));
        self::assertFalse($authorization->canEditProfile($this->profile(2, (new ProfileData())->setAccView(true))));
        self::assertFalse($authorization->canEditProfile($this->profile(3, new ProfileData())));
    }

    #[Test]
    public function editingAssignedProfilesPreservesPermissionsWithoutGrantingNewCombinations(): void
    {
        $existing = (new ProfileData())->setAccViewHistory(true);
        $authorization = $this->authorization(
            actorProfile: (new ProfileData())->setMgmProfiles(true)->setAccViewPass(true)->setAccView(true),
            profiles: [2 => $this->profile(2, $existing)],
            profileMembers: [2 => [new UserDto(id: 2)]]
        );

        self::assertTrue($authorization->canEditProfile($this->profile(2, (clone $existing)->setAccView(true))));
        self::assertFalse($authorization->canEditProfile($this->profile(2, (clone $existing)->setAccViewPass(true))));
    }

    #[Test]
    public function profileGrantsRecognizeEffectiveAccountAdministratorPermissions(): void
    {
        $manager = (new ProfileData())->setMgmProfiles(true);
        $authorization = $this->authorization(actorProfile: $manager, actorFields: ['isAdminAcc' => true]);

        self::assertTrue($authorization->canGrantProfile($this->profile(2, (new ProfileData())->setAccEdit(true))));
        self::assertFalse($authorization->canGrantProfile($this->profile(2, (new ProfileData())->setAccViewPass(true))));
    }

    private function profile(int $id, ProfileData $permissions): UserProfile
    {
        return (new UserProfile(['id' => $id]))->dehydrate($permissions);
    }

    private function authorization(
        ?ProfileData $actorProfile = null,
        ?int $actorId = 1,
        array $actorFields = [],
        array $profiles = [],
        array $profileMembers = [],
        array $groupMembers = [],
        array $groupReferences = []
    ): UserManagementAuthorization {
        $context = $this->createStub(Context::class);
        $context->method('getUserData')->willReturn(new UserDto(id: $actorId));

        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnMap([
            [1, new User($actorFields + ['id' => 1, 'userProfileId' => 1, 'userGroupId' => 1])],
            [2, new User(['id' => 2, 'userProfileId' => 2, 'userGroupId' => 1])],
            [3, new User(['id' => 3, 'isAdminAcc' => true])],
        ]);

        $profileRows = $profiles + [
            1 => $this->profile(1, $actorProfile ?? new ProfileData()),
            2 => $this->profile(2, new ProfileData()),
        ];
        $profileService = $this->createStub(UserProfileService::class);
        $profileService->method('getById')->willReturnCallback(static fn(int $id): UserProfile => $profileRows[$id]);
        $profileService->method('getUsersForProfile')
            ->willReturnCallback(static fn(int $id): array => $profileMembers[$id] ?? []);

        $memberships = $this->createStub(UserToUserGroupService::class);
        $memberships->method('getUsersByGroupId')->willReturnCallback(static fn(int $id): array => $groupMembers[$id] ?? []);
        $groups = $this->createStub(UserGroupService::class);
        $groups->method('getUsageTypesForUpdate')->willReturnCallback(static fn(int $id): array => $groupReferences[$id] ?? []);

        $config = $this->createStub(ConfigDataInterface::class);
        $config->method('getLocalUserDefaultGroup')->willReturn(1);
        $config->method('getLocalUserDefaultProfile')->willReturn(2);

        return new UserManagementAuthorization($context, $users, $profileService, $memberships, $groups, $config);
    }
}
