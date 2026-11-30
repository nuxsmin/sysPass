<?php
/*
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Domain\User\Services;

use SP\Domain\Core\Context\Context;
use SP\Domain\Config\Ports\ConfigDataInterface;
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
    /**
     * @param UserGroupService<UserGroup> $userGroups
     */
    public function __construct(
        private Context $context,
        private UserService $users,
        private UserProfileService $profiles,
        private UserToUserGroupService $groups,
        private UserGroupService $userGroups,
        private ConfigDataInterface $config
    ) {
    }

    public function canGrant(User $user): bool
    {
        [$admin, $actorProfile] = $this->currentActor();
        if ($admin) {
            return true;
        }

        $groupId = $user->getUserGroupId();
        $profileId = $user->getUserProfileId();
        if ($actorProfile === null || !$actorProfile->isMgmUsers()
            || $user->isAdminApp() || $user->isAdminAcc()
            || $groupId === null || $groupId <= 0 || $profileId === null || $profileId <= 0
        ) {
            return false;
        }
        return ($actorProfile->isMgmGroups() || $groupId === $this->config->getLocalUserDefaultGroup())
            && ($actorProfile->isMgmProfiles()
                ? $this->profileIsWithinActorPermissions($profileId, $actorProfile)
                : $profileId === $this->config->getLocalUserDefaultProfile());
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

        return !$user->isAdminApp() && !$user->isAdminAcc();
    }

    public function canUpdate(User $user): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        $id = $user->getId();
        if ($profile === null || !$profile->isMgmUsers() || $id === null || $id <= 0
            || $user->isAdminApp() || $user->isAdminAcc()
        ) {
            return false;
        }
        $existing = $this->users->getById($id);
        if ($existing->isAdminApp() || $existing->isAdminAcc()) {
            return false;
        }
        $groupId = $user->getUserGroupId();
        if ($existing->getUserGroupId() !== $groupId && (!$profile->isMgmGroups() || $groupId === null || $groupId <= 0)) {
            return false;
        }
        return $existing->getUserProfileId() === $user->getUserProfileId()
            || ($profile->isMgmProfiles() && $this->profileIsWithinActorPermissions($user->getUserProfileId(), $profile));
    }

    public function canChangePassword(int $id): bool
    {
        if ($this->context->getUserData()->id === $id) {
            $actor = $this->users->getById($id);
            return !$actor->isDisabled();
        }
        return $this->canManage($id);
    }

    public function canDeleteProfile(): bool
    {
        [$admin, $profile] = $this->currentActor();
        return $admin || ($profile !== null && $profile->isMgmProfiles());
    }

    public function canEditProfile(UserProfile $profile): bool
    {
        [$admin, $actorProfile, $accountAdmin] = $this->currentActor();
        if ($admin) {
            return true;
        }
        $id = $profile->getId();
        if ($actorProfile === null || !$actorProfile->isMgmProfiles() || $id === null || $id <= 0) {
            return false;
        }
        $previous = $this->profiles->getById($id)->hydrate(ProfileData::class);
        $requested = $profile->hydrate(ProfileData::class);
        if (!$previous instanceof ProfileData || !$requested instanceof ProfileData) {
            return false;
        }
        if ($requested->__serialize() === $previous->__serialize()) {
            return true;
        }

        $assignedUsers = $this->profiles->getUsersForProfile($id);
        $userIds = array_map(static fn(object $assigned): int => (int)($assigned->id ?? 0), $assignedUsers);
        return $this->containsNoAdministrators($userIds)
            && $this->profileWithinPermissions(
                $requested,
                $actorProfile,
                $assignedUsers === [] ? null : $previous,
                $accountAdmin
            );
    }

    public function canEditGroup(UserGroup $group): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        $id = $group->getId();
        if ($profile === null || !$profile->isMgmGroups() || $id === null || $id <= 0) {
            return false;
        }
        $newUsers = $group->getUsers();
        if ($newUsers === null) {
            return true;
        }
        $oldUsers = $this->groups->getUsersByGroupId($id);
        return $this->containsNoAdministrators(array_merge(
            array_diff($newUsers, $oldUsers),
            array_diff($oldUsers, $newUsers)
        ));
    }

    public function canCreateGroup(UserGroup $group): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        return $profile !== null && $profile->isMgmGroups()
            && $this->containsNoAdministrators($group->getUsers() ?? []);
    }

    public function canDeleteGroup(int $id): bool
    {
        [$admin, $profile] = $this->currentActor();
        if ($admin) {
            return true;
        }
        if ($profile === null || !$profile->isMgmGroups() || $id <= 0) {
            return false;
        }
        $actor = $this->users->getById((int)$this->context->getUserData()->id);
        if ($id !== $actor->getUserGroupId()) {
            foreach ($this->userGroups->getUsageTypesForUpdate($id) as $reference) {
                if ($reference !== 'UserGroup') {
                    return false;
                }
            }
        }
        return $this->containsNoAdministrators($this->groups->getUsersByGroupId($id));
    }

    /** @param array<int|string> $users */
    private function containsNoAdministrators(array $users): bool
    {
        foreach ($users as $userId) {
            if (!is_numeric($userId) || (int)$userId <= 0) {
                return false;
            }
            $user = $this->users->getById((int)$userId);
            if ($user->isAdminApp() || $user->isAdminAcc()) {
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

        $profile = $this->profiles->getById($profileId)->hydrate(ProfileData::class);
        return $profile instanceof ProfileData && $this->profileWithinPermissions($profile, $actorProfile);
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

        $profile = $userProfile->hydrate(ProfileData::class);
        return $profile instanceof ProfileData && $this->profileWithinPermissions($profile, $actorProfile);
    }

    private function profileWithinPermissions(
        ProfileData $profile,
        ProfileData $actorProfile,
        ?ProfileData $previous = null,
        bool $accountAdmin = false
    ): bool {
        $actorPermissions = $actorProfile->__serialize();
        $previousPermissions = $previous?->__serialize() ?? [];
        foreach ($profile->__serialize() as $key => $value) {
            $position = strrpos($key, "\0");
            $name = $position === false ? $key : substr($key, $position + 1);
            if (is_bool($value) && $value && ($previousPermissions[$key] ?? false) !== true
                && ($actorPermissions[$key] ?? false) !== true
                && !($name === 'accView' && $actorProfile->isAccEdit())
                && !($name === 'accPublicLinks' && $actorProfile->isMgmPublicLinks())
            ) {
                return false;
            }
            if (!is_bool($value) && $value !== [] && $value !== null) {
                return false;
            }
        }

        $requestedActions = $this->compositeActions($profile);
        $previousActions = $this->compositeActions($previous ?? new ProfileData());
        $actorActions = $this->compositeActions($actorProfile);
        $actorActions['history_password'] = $accountAdmin || $actorActions['history_password'];
        foreach ($requestedActions as $action => $granted) {
            if ($granted && !$previousActions[$action] && !$actorActions[$action]) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, bool> */
    private function compositeActions(ProfileData $profile): array
    {
        return [
            'history_password' => $profile->isAccViewHistory() && $profile->isAccViewPass(),
            'history_restore' => $profile->isAccViewHistory() && $profile->isAccEdit(),
            'account_copy' => $profile->isAccAdd() && $profile->isAccView(),
            'global_discovery' => $profile->isAccGlobalSearch() && ($profile->isAccView() || $profile->isAccEdit()),
            'edit_permissions' => $profile->isAccEdit() && $profile->isAccPermission(),
            'edit_private' => $profile->isAccEdit() && $profile->isAccPrivate(),
            'edit_private_group' => $profile->isAccEdit() && $profile->isAccPrivateGroup(),
            'create_permissions' => $profile->isAccAdd() && $profile->isAccPermission(),
            'create_private' => $profile->isAccAdd() && $profile->isAccPrivate(),
            'create_private_group' => $profile->isAccAdd() && $profile->isAccPrivateGroup(),
        ];
    }

    /** @return array{bool, ?ProfileData, bool} */
    private function currentActor(): array
    {
        $id = $this->context->getUserData()->id;
        if ($id === null || $id <= 0) {
            return [false, null, false];
        }

        $actor = $this->users->getById($id);
        if ($actor->isDisabled()) {
            return [false, null, false];
        }
        if ($actor->isAdminApp()) {
            return [true, null, false];
        }
        $profileId = $actor->getUserProfileId();
        if ($profileId === null || $profileId <= 0) {
            return [false, null, false];
        }
        $profile = $this->profiles->getById($profileId)->hydrate(ProfileData::class);

        $accountAdmin = $actor->isAdminAcc() === true;
        if ($profile instanceof ProfileData && $accountAdmin) {
            // The stored accViewPass flag also controls password custom-field visibility.
            $profile->setAccView(true)->setAccViewHistory(true)
                ->setAccEdit(true)->setAccEditPass(true)->setAccAdd(true)->setAccDelete(true)
                ->setAccFiles(true)->setAccPermission(true)->setMgmAccounts(true);
        }

        return [false, $profile instanceof ProfileData ? $profile : null, $accountAdmin];
    }
}
