<?php
declare(strict_types=1);
/*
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

namespace SP\Tests\Generators;

use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserPreferences;

/**
 * Class UserDataGenerator
 */
final class UserDataGenerator extends DataGenerator
{
    public static function buildActiveUser(string $login, int $userGroupId, int $profileId, bool $isAdminApp): User
    {
        return new User([
            'userGroupId' => $userGroupId,
            'userProfileId' => $profileId,
            'login' => $login,
            'ssoLogin' => $login,
            'name' => 'Synthetic ' . $login,
            'email' => $login . '@example.test',
            'pass' => Hash::hashKey('synthetic-pass-' . $login),
            'lastUpdateMPass' => 1528236611,
            'isAdminApp' => $isAdminApp,
            'isAdminAcc' => false,
            'isDisabled' => false,
            'isChangePass' => false,
            'isChangedPass' => false,
            'isLdap' => false,
            'isMigrate' => false,
            'preferences' => Serde::serialize(new UserPreferences(['lang' => 'en_US'])),
        ]);
    }

    public function buildUserData(): User
    {
        return new User($this->getUserProperties());
    }

    /**
     * @return array
     */
    private function getUserProperties(): array
    {
        return [
            'id' => $this->faker->randomNumber(3),
            'name' => $this->faker->name(),
            'email' => $this->faker->email(),
            'login' => $this->faker->name(),
            'ssoLogin' => $this->faker->userName(),
            'notes' => $this->faker->text(),
            'userGroupId' => $this->faker->randomNumber(3),
            'userProfileId' => $this->faker->randomNumber(3),
            'isAdminApp' => $this->faker->boolean(),
            'isAdminAcc' => $this->faker->boolean(),
            'isDisabled' => $this->faker->boolean(),
            'isChangePass' => $this->faker->boolean(),
            'isChangedPass' => $this->faker->boolean(),
            'isLdap' => $this->faker->boolean(),
            'isMigrate' => $this->faker->boolean(),
            'loginCount' => $this->faker->randomNumber(3),
            'lastLogin' => $this->faker->dateTime()->format('Y-m-d H:i:s'),
            'lastUpdate' => $this->faker->dateTime()->format('Y-m-d H:i:s'),
            'preferences' => serialize($this->buildUserPreferencesData()),
            'pass' => $this->faker->password(),
            'hashSalt' => $this->faker->sha1(),
            'mPass' => $this->faker->sha1(),
            'mKey' => $this->faker->sha1(),
            'lastUpdateMPass' => $this->faker->dateTime()->getTimestamp(),
        ];
    }

    public function buildUserPreferencesData(): UserPreferences
    {
        return new UserPreferences($this->getUserPreferencesProperties());
    }

    private function getUserPreferencesProperties(): array
    {
        return [
            'lang' => 'en_US',
            'theme' => $this->faker->colorName(),
            'resultsPerPage' => $this->faker->randomNumber(3),
            'accountLink' => $this->faker->boolean(),
            'sortViews' => $this->faker->boolean(),
            'topNavbar' => $this->faker->boolean(),
            'optionalActions' => $this->faker->boolean(),
            'resultsAsCards' => $this->faker->boolean(),
            'checkNotifications' => $this->faker->boolean(),
            'showAccountSearchFilters' => $this->faker->boolean(),
            'user_id' => $this->faker->randomNumber(3),
        ];
    }
}
