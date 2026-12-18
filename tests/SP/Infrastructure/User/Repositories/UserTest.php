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

use Aura\SqlQuery\Common\DeleteInterface;
use Aura\SqlQuery\Common\InsertInterface;
use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\Common\UpdateInterface;
use Aura\SqlQuery\QueryFactory;
use JsonException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use SP\Domain\Common\Models\Simple as SimpleModel;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Exceptions\UserUpdateException;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Infrastructure\User\Repositories\User;
use SP\Tests\Generators\ConfigDataGenerator;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Class UserTest
 */
#[Group('unitary')]
class UserTest extends UnitaryTestCase
{

    private User                         $user;
    private MockObject|DatabaseInterface $database;

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testGetUsageForUser()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 5
                           && $params['userIdAccount'] === 100
                           && $params['userIdAccountEdit'] === 100
                           && $params['userIdAccountToUser'] === 100
                           && $params['userIdUserToUserGroup'] === 100
                           && $params['userIdPublicLink'] === 100;
                })
            );

        $this->user->getUsageForUser(100);
    }

    /**
     * @throws SPException
     */
    #[Test]
    public function testCreate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $callbackCreate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                $expected = array_filter(
                    $user->toArray(null, ['id']),
                    static fn($value) => $value !== null
                );
                $expected['hashSalt'] = '';

                return count($params) === count($expected)
                       && count(array_diff_assoc($params, $expected)) === 0
                       && is_a($query, InsertInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::exactly(2))
            ->method('runQuery')
            ->with(...self::withConsecutive([$callbackDuplicate], [$callbackCreate]))
            ->willReturn(new QueryResult([]), new QueryResult([1]));

        $this->user->create($user);
    }

    /**
     * @throws SPException
     */
    #[Test]
    public function testCreateWithDuplicate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackDuplicate)
            ->willReturn(new QueryResult([1]));

        $this->expectException(DuplicatedItemException::class);
        $this->expectExceptionMessage('Duplicated user login/email');

        $this->user->create($user);
    }

    #[Test]
    public function testGetUserEmail()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 0
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmail();
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testUpdateOnLogin()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                $count = count(
                    array_diff_assoc(
                        array_intersect_key($params, $user->toArray(['pass', 'name', 'email', 'isLdap'])),
                        $user->toArray(['pass', 'name', 'email', 'isLdap'])
                    )
                );

                return count($params) === 7
                       && $count === 0
                       && $params['id'] === $user->getId()
                       && $params['login'] === $user->getLogin()
                       && $params['ssoLogin'] === $user->getLogin()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateOnLogin($user);

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testUpdateMasterPassById()
    {
        $callbackUpdate = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && ($params['mPass'] ?? null) === 'super_secret'
                       && ($params['mKey'] ?? null) === 'a_key'
                       && $params['id'] === 100
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateMasterPassById(100, 'super_secret', 'a_key');

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testDelete()
    {
        $id = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($id) {
                $query = $arg->getQuery();

                return $query->getBindValues()['id'] === $id
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database->expects(self::once())->method('runQuery')->with($callback);

        $this->user->delete($id);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testGetById()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 1
                           && $params['id'] === 100
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getById(100);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testDeleteByIdBatch()
    {
        $ids = [self::$faker->randomNumber(), self::$faker->randomNumber(), self::$faker->randomNumber()];

        $callback = new Callback(
            static function (QueryData $arg) use ($ids) {
                $query = $arg->getQuery();
                $values = $query->getBindValues();

                return count($values) === 3
                       && array_shift($values) === array_shift($ids)
                       && array_shift($values) === array_shift($ids)
                       && array_shift($values) === array_shift($ids)
                       && $arg->getMapClassName() === SimpleModel::class
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->user->deleteByIdBatch($ids);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testDeleteByIdBatchWithNoIds(): void
    {
        $this->database
            ->expects(self::never())
            ->method('runQuery');

        $this->user->deleteByIdBatch([]);
    }

    #[Test]
    public function testGetAll()
    {
        $callback = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                return $arg->getMapClassName() === UserModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->user->getAll();
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testUpdateLastLoginById()
    {
        $callbackUpdate = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 1
                       && $params['id'] === 100
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateLastLoginById(100);

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testGetByLogin()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['login'] === 'a_login'
                           && $params['ssoLogin'] === 'a_login'
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getByLogin('a_login');
    }

    /**
     * @throws DuplicatedItemException
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testUpdate()
    {
        $user = UserDataGenerator::factory()->buildUserData();
        $begin = self::once();
        $queries = self::exactly(3);
        $this->database->expects($begin)->method('beginTransaction')->willReturn(true);
        $this->database->expects(self::once())->method('endTransaction')
            ->willReturnCallback(static function () use ($queries): bool {
                self::assertSame(3, $queries->numberOfInvocations());

                return true;
            });
        $this->database->expects(self::never())->method('rollbackTransaction');

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 4
                       && $params['id'] === $user->getId()
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                $fields = [
                    'id', 'login', 'ssoLogin', 'name', 'email', 'notes', 'userGroupId', 'userProfileId',
                    'isAdminApp', 'isAdminAcc', 'isDisabled', 'isChangePass', 'isLdap',
                ];

                return count($params) === count($fields)
                       && count(array_diff_assoc($params, $user->toArray($fields))) === 0
                       && is_a($query, UpdateInterface::class)
                       && str_contains($query->getStatement(), 'NOW()')
                       && !str_contains($query->getStatement(), ':lastUpdate');
            }
        );

        $this->database
            ->expects($queries)
            ->method('runQuery')
            ->with(...self::withConsecutive([self::targetLock($user, $begin)], [$callbackDuplicate], [$callbackUpdate]))
            ->willReturn(new QueryResult([$user]), new QueryResult(), new QueryResult(affectedNumRows: 1));

        self::assertSame(1, $this->user->update($user));
    }

    #[Test]
    public function actorAuthorizedUpdateLocksTheCurrentRowsBeforeWriting(): void
    {
        $inTransaction = false;
        $this->database->expects(self::once())->method('beginTransaction')
            ->willReturnCallback(static function () use (&$inTransaction): bool {
                return $inTransaction = true;
            });
        $this->database->expects(self::once())->method('endTransaction')->willReturn(true);
        $this->database->expects(self::exactly(3))->method('runQuery')
            ->willReturnCallback(static function (QueryData $data) use (&$inTransaction): QueryResult {
                self::assertTrue($inTransaction);
                $query = $data->getQuery();
                if ($query instanceof SelectInterface) {
                    self::assertStringContainsString('FOR UPDATE', $query->getStatement());
                    if ($query->getBindValues() === ['profileId' => 3]) {
                        return new QueryResult([(new UserProfile())->dehydrate((new ProfileData())->setMgmUsers(true))]);
                    }
                    self::assertSame(['actorId' => 1, 'targetId' => 7], $query->getBindValues());

                    return new QueryResult([new UserModel(['id' => 1, 'userProfileId' => 3]), new UserModel(['id' => 7])]);
                }

                self::assertInstanceOf(UpdateInterface::class, $query);
                self::assertSame(['name' => 'Updated', 'notes' => 'Notes', 'id' => 7], $query->getBindValues());

                return new QueryResult(affectedNumRows: 1);
            });

        self::assertSame(1, $this->user->update(
            new UserModel(['id' => 7, 'name' => 'Updated', 'notes' => 'Notes']),
            detailsOnly: true,
            actorId: 1,
        ));
    }

    #[Test]
    public function demotedActorCannotWriteSecurityFieldsAfterTheRoleLock(): void
    {
        $this->database->expects(self::once())->method('beginTransaction')->willReturn(true);
        $this->database->expects(self::never())->method('endTransaction');
        $this->database->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $this->database->expects(self::once())->method('runQuery')
            ->with(self::callback(static fn(QueryData $data): bool => str_contains($data->getQuery()->getStatement(), 'FOR UPDATE')))
            ->willReturn(new QueryResult([new UserModel(['id' => 1, 'isAdminApp' => false])]));

        $this->expectException(UserUpdateException::class);
        $this->user->update(new UserModel(['id' => 7, 'isAdminApp' => true]), actorId: 1);
    }

    #[Test]
    public function actorWithoutCurrentManagementPermissionCannotWriteOrdinaryDetails(): void
    {
        $this->database->expects(self::once())->method('beginTransaction')->willReturn(true);
        $this->database->expects(self::never())->method('endTransaction');
        $this->database->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $this->database->expects(self::exactly(2))->method('runQuery')->willReturn(
            new QueryResult([new UserModel(['id' => 1, 'userProfileId' => 3])]),
            new QueryResult([(new UserProfile())->dehydrate(new ProfileData())]),
        );

        $this->expectExceptionCode(UserUpdateException::EDIT_DENIED);
        $this->user->update(new UserModel(['id' => 7, 'name' => 'Updated']), detailsOnly: true, actorId: 1);
    }

    /**
     * @throws SPException
     */
    #[Test]
    public function testUpdateWithDuplicate()
    {
        $user = UserDataGenerator::factory()->buildUserData()->mutate(['isDisabled' => true]);
        $stored = $user->mutate(['isDisabled' => false]);
        $begin = self::once();
        $queries = self::exactly(2);
        $this->database->expects($begin)->method('beginTransaction')->willReturn(true);
        $this->database->expects(self::never())->method('endTransaction');
        $this->database->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use ($queries): bool {
                self::assertSame(2, $queries->numberOfInvocations());

                return true;
            });

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 4
                       && $params['id'] === $user->getId()
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects($queries)
            ->method('runQuery')
            ->with(...self::withConsecutive([self::targetLock($user, $begin)], [$callbackDuplicate]))
            ->willReturn(new QueryResult([$stored]), new QueryResult([1]));

        $this->expectException(DuplicatedItemException::class);
        $this->expectExceptionMessage('Duplicated user login/email');

        $this->user->update($user);
    }

    private static function targetLock(UserModel $user, InvokedCount $begin): Callback
    {
        return new Callback(static function (QueryData $data) use ($user, $begin): bool {
            $query = $data->getQuery();
            $statement = $query->getStatement();

            return $begin->numberOfInvocations() === 1
                && $query instanceof SelectInterface
                && $data->getMapClassName() === UserModel::class
                && $query->getBindValues() === ['actorId' => null, 'targetId' => $user->getId()]
                && preg_match('/\bFROM\s+`User`\s+WHERE\s+`?id`? IN \(:actorId, :targetId\)/', $statement) === 1
                && str_contains($statement, 'FOR UPDATE');
        });
    }

    #[Test]
    public function testGetUserEmailById()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && array_shift($params) === 100
                           && array_shift($params) === 200
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmailById([100, 200]);
    }

    #[Test]
    public function testCheckExistsByLogin()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['login'] === 'a_login'
                           && $params['ssoLogin'] === 'a_login'
                           && $queryData->getMapClassName() === SimpleModel::class;
                })
            )
            ->willReturn(new QueryResult([1]));

        $out = $this->user->checkExistsByLogin('a_login');

        $this->assertTrue($out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testGetUserEmailForGroup()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['userGroupIdUser'] === 100
                           && $params['userGroupIdUserToUserGroup'] === 100
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmailForGroup(100);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testSearch()
    {
        $item = new ItemSearchDto(self::$faker->name);

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();
                $searchStringLike = '%' . $item->getSeachString() . '%';

                return count($params) === 2
                       && $params['name'] === $searchStringLike
                       && $params['login'] === $searchStringLike
                       && $arg->getMapClassName() === UserModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testSearchWithNoString()
    {
        $item = new ItemSearchDto();

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 0
                       && $arg->getMapClassName() === UserModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[Test]
    public function testSearchWithAdmin()
    {
        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => true,
                                     ]
                                 )
            )
        );

        $item = new ItemSearchDto(self::$faker->name);

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();
                $searchStringLike = '%' . $item->getSeachString() . '%';

                return count($params) === 2
                       && $params['name'] === $searchStringLike
                       && $params['login'] === $searchStringLike
                       && $arg->getMapClassName() === UserModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws JsonException
     * @throws QueryException
     */
    #[Test]
    public function testUpdatePreferencesById()
    {
        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($userPreferences) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 2
                       && $params['id'] === 100
                       && $params['preferences'] === $userPreferences->toJson()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $this->user->updatePreferencesById(100, $userPreferences);
    }

    #[Test]
    public function locksAndMergesTheStoredPreferencesBeforeSaving(): void
    {
        $stored = new UserModel(['preferences' => '{"themeMode":"auto","resultsPerPage":27}']);
        $this->database->expects(self::once())->method('beginTransaction')->willReturn(true);
        $this->database->expects(self::once())->method('endTransaction')->willReturn(true);
        $this->database->expects(self::exactly(2))->method('runQuery')->willReturnCallback(
            static function (QueryData $arg) use ($stored): QueryResult {
                $query = $arg->getQuery();
                $params = $query->getBindValues();
                self::assertSame(100, $params['id']);
                if ($query instanceof SelectInterface) {
                    self::assertStringContainsString('FOR UPDATE', $query->getStatement());
                    return new QueryResult([$stored]);
                }

                self::assertInstanceOf(UpdateInterface::class, $query);
                $preferences = json_decode($params['preferences'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('dark', $preferences['themeMode']);
                self::assertSame(27, $preferences['resultsPerPage']);
                return new QueryResult(null, 1);
            }
        );

        $saved = $this->user->patchPreferencesById(100, ['themeMode' => 'dark']);

        self::assertInstanceOf(UserPreferences::class, $saved);
        self::assertSame('dark', $saved->getThemeMode());
        self::assertSame(27, $saved->getResultsPerPage());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testUpdatePassById()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 5
                       && $params['id'] === $user->getId()
                       && $params['pass'] === $user->getPass()
                       && $params['isChangePass'] === $user->isChangePass()
                       && $params['isChangedPass'] === $user->isChangedPass()
                       && $params['isMigrate'] === $user->isMigrate()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $this->user->updatePassById($user);
    }

    protected function buildConfig(): ConfigFileService
    {
        return self::createConfiguredStub(ConfigFileService::class, [
            'getConfigData' => ConfigDataGenerator::factory()->buildConfigData(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $queryFactory = new QueryFactory('mysql');

        $this->user = new User(
            $this->database,
            $this->context,
            $this->eventDispatcherStub,
            $queryFactory,
        );
    }
}
