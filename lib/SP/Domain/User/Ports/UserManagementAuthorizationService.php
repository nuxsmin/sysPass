<?php
/*
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Domain\User\Ports;

use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Models\UserGroup;

interface UserManagementAuthorizationService
{
    public function canGrant(User $user): bool;
    public function canUpdate(User $user): bool;
    public function canManage(int $id): bool;
    public function canChangePassword(int $id): bool;
    public function canGrantProfile(UserProfile $userProfile): bool;
    public function canDeleteProfile(): bool;
    public function canEditProfile(UserProfile $profile): bool;
    public function canEditGroup(UserGroup $group): bool;
    public function canCreateGroup(UserGroup $group): bool;
    public function canDeleteGroup(int $id): bool;
}
