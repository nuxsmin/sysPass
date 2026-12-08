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

namespace SP\Tests\Infrastructure\User\Repositories;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Exceptions\UserUpdateException;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserPreferences;
use SP\Infrastructure\User\Repositories\User;
use SP\Tests\DatabaseRepositoryTestCase;

use function SP\Tests\getDbHandler;

/**
 * DB-backed tests for the User repository queries.
 */
#[Group('integration')]
final class UserDbTest extends DatabaseRepositoryTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User($this->db, $this->context, $this->eventDispatcher, $this->queryFactory);
    }

    #[Test]
    public function concurrentDemotionBlocksAnEditAndTheCommittedRoleDeniesRetry(): void
    {
        $edit = $this->dbHandler->getConnection();
        $demote = getDbHandler()->getConnection();
        $before = $this->user->getById(3)->getData(UserModel::class);
        $update = $before->mutate(['name' => 'Changed user']);
        $previousTimeout = (int)$edit->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
        $edit->exec('SET innodb_lock_wait_timeout = 1');
        $demote->beginTransaction();
        try {
            $demote->exec('UPDATE User SET isAdminApp = 0 WHERE id = 1');
            self::assertTrue($this->user->getById(1)->getData(UserModel::class)->isAdminApp());
            try {
                $this->user->update($update, actorId: 1);
                self::fail('The edit must wait for the pending role change');
            } catch (QueryException $e) {
                self::assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
            }
            self::assertFalse($edit->inTransaction());
            $demote->commit();

            try {
                $this->user->update($update, actorId: 1);
                self::fail('The committed demotion must deny the edit');
            } catch (UserUpdateException $e) {
                self::assertSame(UserUpdateException::SECURITY_FIELDS_DENIED, $e->getCode());
            }
            self::assertSame($before->getName(), $this->user->getById(3)->getData(UserModel::class)->getName());
        } finally {
            if ($demote->inTransaction()) {
                $demote->rollBack();
            }
            $edit->exec('SET innodb_lock_wait_timeout = ' . $previousTimeout);
        }
    }

    #[Test]
    public function authorizedUpdatePersistsTheUserAndRejectsAnotherUsersEmail(): void
    {
        $target = $this->user->getById(3)->getData(UserModel::class);
        $other = $this->user->getById(4)->getData(UserModel::class);

        self::assertSame(1, $this->user->update($target->mutate(['name' => 'Updated']), actorId: 1));
        self::assertSame('Updated', $this->user->getById(3)->getData(UserModel::class)->getName());

        try {
            $this->user->update($target->mutate(['email' => $other->getEmail()]), actorId: 1);
            self::fail('An email already used by another User must be rejected');
        } catch (DuplicatedItemException) {
            $after = $this->user->getById(3)->getData(UserModel::class);
            self::assertSame($target->getEmail(), $after->getEmail());
            self::assertSame('Updated', $after->getName());
        }
    }

    #[Test]
    public function checkExistsByLoginMatchesTheLogin(): void
    {
        self::assertTrue($this->user->checkExistsByLogin('user_a'));
        self::assertFalse($this->user->checkExistsByLogin('nobody'));
    }

    #[Test]
    public function patchesLegacyPreferencesAndPreservesFieldsAcrossSubsequentSaves(): void
    {
        $legacy = 'O:37:"SP\Domain\User\Models\UserPreferences":2:{s:4:"lang";s:5:"en_US";s:14:"resultsPerPage";i:24;}';
        $statement = $this->dbHandler->getConnection()->prepare('UPDATE User SET preferences = :preferences WHERE id = 3');
        $statement->execute(['preferences' => $legacy]);

        $appearance = $this->user->patchPreferencesById(3, ['themeMode' => 'dark']);
        self::assertSame('dark', $appearance->getThemeMode());
        self::assertSame(24, $appearance->getResultsPerPage());
        self::assertSame('en_US', $appearance->getLang());

        $this->user->patchPreferencesById(3, ['resultsPerPage' => 27]);
        $stored = $this->user->getById(3)->getData(UserModel::class)->hydrate(UserPreferences::class);
        self::assertInstanceOf(UserPreferences::class, $stored);
        self::assertSame('dark', $stored->getThemeMode());
        self::assertSame(27, $stored->getResultsPerPage());
        self::assertSame('en_US', $stored->getLang());
    }

    #[Test]
    public function checkExistsByLoginMatchesTheSsoLoginOfAUser(): void
    {
        $this->executeSql("UPDATE User SET ssoLogin = 'sso_only' WHERE id = 4");

        self::assertTrue($this->user->checkExistsByLogin('sso_only'));
    }

    #[Test]
    public function getByLoginReturnsTheUserAndItsGroupName(): void
    {
        $result = $this->user->getByLogin('user_a');

        self::assertSame(1, $result->getNumRows());

        $user = $result->getData(UserModel::class);

        self::assertSame(3, $user->getId());
        self::assertSame('User A', $user->getName());
        self::assertSame('Demo', $user->toArray(['userGroupName'])['userGroupName']);
    }

    #[Test]
    public function getByLoginMatchesTheSsoLoginOfAUser(): void
    {
        $this->executeSql("UPDATE User SET ssoLogin = 'sso_only' WHERE id = 4");

        $result = $this->user->getByLogin('sso_only');

        self::assertSame(1, $result->getNumRows());
        self::assertSame(4, $result->getData(UserModel::class)->getId());
    }

    #[Test]
    public function getByLoginReturnsBothCandidatesForAnAmbiguousLogin(): void
    {
        $this->executeSql("UPDATE User SET ssoLogin = 'user_a' WHERE id = 4");

        self::assertSame(2, $this->user->getByLogin('user_a')->getNumRows());
    }

    #[Test]
    public function firstLoginStoresTheWrapperAndPreservesThePrimaryPasswordHash(): void
    {
        $before = $this->user->getById(3)->getData(UserModel::class);

        self::assertSame(1, $this->user->updateMasterPassById(3, 'synthetic-wrapper', 'synthetic-wrapper-key'));

        $after = $this->user->getById(3)->getData(UserModel::class);
        self::assertSame($before->getPass(), $after->getPass());
        self::assertSame('synthetic-wrapper', $after->getMPass());
        self::assertSame('synthetic-wrapper-key', $after->getMKey());
    }

    #[Test]
    public function aStaleLoginCannotOverwriteTheNewerWrapper(): void
    {
        $snapshot = \SP\Domain\User\Dtos\UserDto::fromModel($this->user->getById(3)->getData(UserModel::class));

        self::assertSame(1, $this->user->updateMasterPassById(3, 'first-wrapper', 'first-key', $snapshot));
        self::assertSame(0, $this->user->updateMasterPassById(3, 'stale-wrapper', 'stale-key', $snapshot));
        self::assertSame('first-wrapper', $this->user->getById(3)->getData(UserModel::class)->getMPass());
    }

    #[Test]
    public function aPasswordChangeWithUnchangedFlagsRejectsTheDeferredWrapper(): void
    {
        $snapshot = \SP\Domain\User\Dtos\UserDto::fromModel($this->user->getById(3)->getData(UserModel::class));
        $this->executeSql("UPDATE User SET pass = 'new-password-hash' WHERE id = 3");

        self::assertSame(0, $this->user->updateMasterPassById(3, 'stale-wrapper', 'stale-key', $snapshot));
        $current = $this->user->getById(3)->getData(UserModel::class);
        self::assertSame($snapshot->mPass, $current->getMPass());
        self::assertSame('new-password-hash', $current->getPass());
    }

    #[Test]
    public function updateOnLoginUpdatesTheUserMatchedByLogin(): void
    {
        $affected = $this->user->updateOnLogin(new UserModel([
            'id' => 3,
            'login' => 'user_a',
            'pass' => 'new_pass',
            'name' => 'Updated User A',
            'email' => 'updated@syspass.org',
            'isLdap' => true,
        ]));

        self::assertSame(1, $affected);

        $user = $this->user->getById(3)->getData(UserModel::class);

        self::assertSame('new_pass', $user->getPass());
        self::assertSame('Updated User A', $user->getName());
        self::assertSame('updated@syspass.org', $user->getEmail());
        self::assertSame(1, $user->getLoginCount());
    }

    #[Test]
    public function updateOnLoginUpdatesTheUserMatchedBySsoLogin(): void
    {
        $this->executeSql("UPDATE User SET ssoLogin = 'sso_only' WHERE id = 4");

        $affected = $this->user->updateOnLogin(new UserModel([
            'id' => 4,
            'login' => 'sso_only',
            'pass' => 'sso_pass',
            'name' => 'SSO User B',
            'email' => 'sso@syspass.org',
            'isLdap' => true,
        ]));

        self::assertSame(1, $affected);
        self::assertSame('SSO User B', $this->user->getById(4)->getData(UserModel::class)->getName());
    }

    #[Test]
    public function updatePassByIdClearsTheHashSalt(): void
    {
        $affected = $this->user->updatePassById(new UserModel([
            'id' => 3,
            'pass' => 'new_pass',
            'isChangePass' => false,
            'isChangedPass' => false,
            'isMigrate' => false,
        ]));

        self::assertSame(1, $affected);

        $user = $this->user->getById(3)->getData(UserModel::class);

        self::assertSame('new_pass', $user->getPass());
        self::assertSame('', $user->toArray(['hashSalt'])['hashSalt']);
    }

    #[Test]
    public function getUserEmailForGroupReturnsTheEnabledUsersWithEmail(): void
    {
        $result = $this->user->getUserEmailForGroup(2);

        self::assertSame(['demo', 'user_a', 'user_b'], array_map(
            static fn(UserModel $user) => $user->getLogin(),
            $result->getDataAsArray(UserModel::class)
        ));

        self::assertSame(['demo@syspass.org', 'user_a@syspass.org', 'user_b@syspass.org'], array_map(
            static fn(UserModel $user) => $user->getEmail(),
            $result->getDataAsArray(UserModel::class)
        ));
    }

    #[Test]
    public function getUsageForUserReturnsTheAccountsAndGroupsUsingTheUser(): void
    {
        $rows = $this->user->getUsageForUser(3)->getDataAsArray();

        $items = array_map(
            static fn($row) => [(int)$row->id, $row->ref],
            $rows
        );

        sort($items);

        self::assertSame(
            [
                [1, 'Account'],
                [2, 'UserGroup'],
                [3, 'Account'],
                [4, 'Account'],
            ],
            $items
        );
    }

    #[Test]
    public function searchAsAdminIncludesAdminAccounts(): void
    {
        $result = $this->user->search(new ItemSearchDto('admin'));

        self::assertContains(1, array_map(
            static fn(UserModel $user) => $user->getId(),
            $result->getDataAsArray(UserModel::class)
        ));
    }

    #[Test]
    public function searchAsNonAdminNeverReturnsAdminAccounts(): void
    {
        $this->asNonAdminUser();

        $result = $this->user->search(new ItemSearchDto('admin'));

        self::assertNotContains(1, array_map(
            static fn(UserModel $user) => $user->getId(),
            $result->getDataAsArray(UserModel::class)
        ));
    }
}
