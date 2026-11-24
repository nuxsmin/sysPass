<?php
/*
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Domain\User\Services;

use SP\Domain\Core\Context\Context;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Domain\User\Ports\UserManagementAuthorizationService;
use SP\Domain\User\Ports\UserToUserGroupService;
use SP\Domain\User\Ports\UserGroupService;

final readonly class UserManagementAuthorization implements UserManagementAuthorizationService
{
    public function __construct(
        private Context $context,
        private UserService $users,
        private UserProfileService $profiles,
        private UserToUserGroupService $groups,
        private UserGroupService $userGroups
    ) {
    }

    public function canGrant(User $user): bool
    {
        [$admin, $actorProfile] = $this->currentActor();
        if ($admin) {
            return true;
        }

        return $actorProfile !== null && $actorProfile->isMgmUsers()
            && !$user->isAdminApp() && !$user->isAdminAcc()
            && $this->isInActorGroup($user)
            && $this->profileIsWithinActorPermissions($user->getUserProfileId(), $actorProfile);
    }

    public function canManage(int $id): bool
    {
        [$admin, $actorProfile] = $this->currentActor();
        if ($admin) {
            return true;
        }

        if ($actorProfile === null || !$actorProfile->isMgmUsers()) {
            return false;
        }

        $user = $this->users->getById($id);

        return !$user->isAdminApp() && !$user->isAdminAcc()
            && $this->isInActorGroup($user)
            && $this->profileIsWithinActorPermissions($user->getUserProfileId(), $actorProfile);
    }

    public function canChangePassword(int $id): bool
    {
        if ($this->context->getUserData()->id === $id) {
            $actor = $this->users->getById($id);
            return !$actor->isDisabled();
        }
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        if ($profile === null || !$profile->isMgmUsers()) {
            return false;
        }
        $target = $this->users->getById($id);
        return !$target->isAdminApp() && !$target->isAdminAcc();
    }

    private function isInActorGroup(User $user, ?int $managedGroupId = null): bool
    {
        $actor = $this->users->getById((int)$this->context->getUserData()->id);
        if ($actor->getUserGroupId() === null || $user->getUserGroupId() !== $actor->getUserGroupId()) {
            return false;
        }
        if ($user->getId() === null || $user->getId() <= 0) {
            return true;
        }
        $actorGroups = [$actor->getUserGroupId()];
        foreach ($this->groups->getGroupsForUser((int)$actor->getId()) as $group) {
            $actorGroups[] = $group->getUserGroupId();
        }
        foreach ($this->groups->getGroupsForUser($user->getId()) as $group) {
            if ($managedGroupId !== null && $group->getUserGroupId() === $managedGroupId) {
                continue;
            }
            if ($group->getUserGroupId() === null || !in_array($group->getUserGroupId(), $actorGroups, true)) {
                return false;
            }
        }
        return true;
    }

    public function canEditProfile(UserProfile $profile): bool
    {
        [$admin, $actorProfile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        $id = $profile->getId();
        if ($actorProfile === null || !$actorProfile->isMgmProfiles() || $id === null || $id <= 0
            || !$this->profileWithinPermissions($profile, $actorProfile)
            || !$this->profileIsWithinActorPermissions($id, $actorProfile)
        ) {
            return false;
        }
        foreach ($this->profiles->getUsersForProfile($id) as $assigned) {
            $userId = (int)($assigned->id ?? 0);
            if ($userId <= 0) {
                return false;
            }
            $user = $this->users->getById($userId);
            if ($user->isAdminApp() || $user->isAdminAcc() || !$this->isInActorGroup($user)) {
                return false;
            }
        }
        return true;
    }

    public function canEditGroup(UserGroup $group): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        $actor = $this->users->getById((int)$this->context->getUserData()->id);
        $id = $group->getId();
        if ($profile === null || !$profile->isMgmGroups() || $id === null || $id <= 0) {
            return false;
        }
        if ($id !== $actor->getUserGroupId()) {
            foreach ($this->userGroups->getUsage($id) as $usage) {
                if (($usage->ref ?? null) !== 'UserGroup') {
                    return false;
                }
            }
        }
        $users = array_unique(array_merge($this->groups->getUsersByGroupId($id), $group->getUsers() ?? []));
        return $this->canManageGroupMembers($users, $profile, $id);
    }

    public function canCreateGroup(UserGroup $group): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        return $profile !== null && $profile->isMgmGroups()
            && $this->canManageGroupMembers($group->getUsers() ?? [], $profile);
    }

    public function canDeleteGroup(int $id): bool
    {
        return $this->canEditGroup(new UserGroup(['id' => $id]));
    }

    private function canManageGroupMembers(array $users, ProfileData $profile, ?int $managedGroupId = null): bool
    {
        foreach ($users as $userId) {
            if (!is_numeric($userId) || (int)$userId <= 0) {
                return false;
            }
            $user = $this->users->getById((int)$userId);
            if ($user->isAdminApp() || $user->isAdminAcc() || !$this->isInActorGroup($user, $managedGroupId)
                || !$this->profileIsWithinActorPermissions($user->getUserProfileId(), $profile)
            ) {
                return false;
            }
        }
        return true;
    }

    private function profileIsWithinActorPermissions(?int $profileId, ProfileData $actorProfile): bool
    {
        if ($profileId === null || $profileId <= 0) {
            return false;
        }

        return $this->profileWithinPermissions($this->profiles->getById($profileId), $actorProfile);
    }

    public function canGrantProfile(UserProfile $userProfile): bool
    {
        [$admin, $actorProfile] = $this->currentActor();
        if ($admin) {
            return true;
        }

        if ($actorProfile === null || !$actorProfile->isMgmProfiles()) {
            return false;
        }

        return $this->profileWithinPermissions($userProfile, $actorProfile);
    }

    private function profileWithinPermissions(UserProfile $userProfile, ProfileData $actorProfile): bool
    {
        $profile = $userProfile->hydrate(ProfileData::class);
        if (!$profile instanceof ProfileData) {
            return false;
        }

        $actorPermissions = $actorProfile->__serialize();
        foreach ($profile->__serialize() as $key => $value) {
            if (is_bool($value) && $value && ($actorPermissions[$key] ?? false) !== true) {
                return false;
            }
            if (!is_bool($value) && $value !== [] && $value !== null) {
                return false;
            }
        }

        return true;
    }

    /** @return array{bool, ?ProfileData} */
    private function currentActor(): array
    {
        $id = $this->context->getUserData()->id;
        if ($id === null || $id <= 0) {
            return [false, null];
        }

        $actor = $this->users->getById($id);
        if ($actor->isDisabled()) {
            return [false, null];
        }
        if ($actor->isAdminApp()) {
            return [true, null];
        }
        $profileId = $actor->getUserProfileId();
        if ($profileId === null || $profileId <= 0) {
            return [false, null];
        }
        $profile = $this->profiles->getById($profileId)->hydrate(ProfileData::class);

        return [false, $profile instanceof ProfileData ? $profile : null];
    }
}
