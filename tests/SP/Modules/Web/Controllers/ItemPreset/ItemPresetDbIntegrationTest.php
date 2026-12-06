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

namespace SP\Tests\Modules\Web\Controllers\ItemPreset;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\ItemPreset\Models\AccountPermission;
use SP\Domain\ItemPreset\Models\Password;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for account password and permission presets.
 */
#[Group('integration')]
final class ItemPresetDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';

    private int $passwordPresetId;
    private int $permissionPresetId;

    /**
     * @throws ConstraintException
     * @throws Exception
     * @throws QueryException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->passwordPresetId = $this->seedItemPreset(
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
            2,
            null,
            null,
            7,
            new Password(12, true, true, true, true, true, false, 30, 4, '^[a-z]+$')
        );

        $this->permissionPresetId = $this->seedItemPreset(
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
            3,
            null,
            null,
            7,
            new AccountPermission([2], [3], [1], [2])
        );
    }

    #[Test]
    public function deleteGetEnforcesAccessAndRecordsPersistedPresetDeletion(): void
    {
        $pdo = getDbHandler()->getConnection();
        $rowId = $this->passwordPresetId;
        $firstBatchId = $this->permissionPresetId;
        $password = new Password(12, true, true, true, true, true, false, 30, 4, '^[a-z]+$');
        $secondBatchId = $this->seedItemPreset(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, 2, null, null, 8, $password);
        $mixedId = $this->seedItemPreset(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, 2, null, null, 9, $password);

        $overrides = $this->eventLogOverrides('delete.itemPreset', 'delete.itemPreset.selection');
        $unprivileged = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['id' => 3, 'login' => 'user_a', 'isAdminApp' => false, 'isAdminAcc' => false]),
            'getUserProfile' => new ProfileData(),
        ]);
        $anonymous = self::createConfiguredStub(SessionContext::class, ['getUserData' => new UserDto()]);
        $incomplete = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
        ]);

        $readRows = static fn() => $pdo->query('SELECT * FROM ItemPreset ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn() => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN ('delete.itemPreset', 'delete.itemPreset.selection') ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $before = $readRows();
        $auditBefore = $readAudit();
        $jsonRequest = ['HTTP_ACCEPT' => 'application/json'];
        $routes = [
            ['itemPreset/delete/' . $rowId, []],
            ['itemPreset/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ];

        foreach ($routes as [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $unprivileged], $jsonRequest);
            $this->assertDeletionResponse($result, 'ERROR', self::DENIED_MESSAGE);
            self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'ACL denial must preserve presets and deletion events');
            foreach ([$anonymous, $incomplete] as $context) {
                $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                $this->assertDeletionResponse($result, 10, 'Session not started or timed out');
                self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Session rejection must preserve presets and deletion events');
            }
        }

        $missingId = 900001;
        foreach ([
            ['itemPreset/delete/' . $missingId, [], 'Value not found'],
            ['itemPreset/delete', ['items' => [$missingId, 900002]], 'Error while deleting the values'],
        ] as [$route, $query, $description]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $this->assertDeletionResponse($result, 'ERROR', $description);
            self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Missing-target rejection must preserve presets and deletion events');
        }

        foreach ([[$mixedId, $missingId], [$mixedId, $mixedId]] as $ids) {
            $mixed = $this->dispatch('get', 'itemPreset/delete', ['items' => $ids], [], $overrides, $jsonRequest);
            $this->assertDeletionResponse($mixed, 'ERROR', 'Error while deleting the values');
            self::assertTrue($before === $readRows(), 'Rejected selection must preserve every preset');
            self::assertTrue($auditBefore === $readAudit(), 'Rejected selection must not emit deletion events');
        }

        $empty = $this->dispatch('get', 'itemPreset/delete', ['items' => []], [], $overrides, $jsonRequest);
        $this->assertDeletionResponse($empty, 'OK', 'Values deleted');
        self::assertTrue($before === $readRows() && $auditBefore === $readAudit(), 'Empty selection must preserve presets and deletion events');

        foreach ([
            [$routes[0], [$rowId], 'delete.itemPreset', 'Value deleted', 'Value deleted' . PHP_EOL . 'ID: ' . $rowId],
            [$routes[1], [$firstBatchId, $secondBatchId], 'delete.itemPreset.selection', 'Values deleted', 'Values deleted'],
        ] as [[$route, $query], $deletedIds, $action, $message, $description]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides, $jsonRequest);
            $this->assertDeletionResponse($result, 'OK', $message);
            $before = array_values(array_filter($before, static fn(array $row): bool => !in_array((int)$row['id'], $deletedIds, true)));
            self::assertTrue($before === $readRows(), 'Successful deletion must remove only the requested presets');
            $events = $readAudit();
            self::assertCount(count($auditBefore) + 1, $events);
            self::assertTrue($auditBefore === array_slice($events, 0, count($auditBefore)), 'Existing audit events must be preserved');
            $event = $events[count($auditBefore)];
            self::assertTrue(
                $event['action'] === $action && (int)$event['userId'] === 1 && $event['login'] === 'admin'
                    && $event['level'] === 'INFO' && $event['description'] === $description,
                'Deletion audit must identify the actor and record the expected row or selection event'
            );
            $auditBefore = $events;
        }
    }

    private function assertDeletionResponse(array $result, string|int $status, string $description): void
    {
        self::assertSame(200, $result['code']);
        $expected = $status === 10
            ? ['status' => 10, 'description' => $description, 'data' => [], 'messages' => []]
            : ['status' => $status, 'description' => $description, 'data' => null];
        self::assertTrue(json_decode($result['body'], true) === $expected, 'GET deletion must return the expected response envelope');
    }

    private function eventLogOverrides(string ...$actions): array
    {
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => $actions,
        ]));
        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);

        return [
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
        ];
    }

    private function readPresetRows(): array
    {
        return getDbHandler()->getConnection()->query('SELECT * FROM ItemPreset ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertOnlyPresetAdded(array $before): array
    {
        $after = $this->readPresetRows();
        self::assertCount(count($before) + 1, $after);
        self::assertSame($before, array_slice($after, 0, count($before)));

        return $after[count($before)];
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function passwordCreateFormRendersDefaults(): void
    {
        $result = $this->dispatch('get', 'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('frmItemPreset', $html);
        self::assertStringContainsString('name="length"', $html);
        self::assertStringContainsString('name="use_numbers_enabled"', $html);
        self::assertStringContainsString('itemPreset/saveCreate', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function permissionCreateFormRendersPermissionSelectors(): void
    {
        $result = $this->dispatch('get', 'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('frmItemPreset', $html);
        self::assertStringContainsString('name="users_view[]"', $html);
        self::assertStringContainsString('name="user_groups_edit[]"', $html);
        self::assertStringContainsString('itemPreset/saveCreate', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function passwordCreatePersistsDataAndHash(): void
    {
        $route = 'itemPreset/saveCreate';
        $overrides = $this->eventLogOverrides('create.itemPreset');
        $fields = [
            'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
            'user_id' => '1',
            'priority' => '5',
            'length' => '16',
            'use_numbers_enabled' => '1',
            'use_letters_enabled' => '1',
            'use_symbols_enabled' => '1',
            'expire_time' => '10',
        ];
        $pdo = getDbHandler()->getConnection();
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.itemPreset' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $presetsBefore = $this->readPresetRows();
        $auditBefore = $readAudit();

        $result = $this->dispatch('post', $route, [], $fields, $overrides);
        $this->assertJsonOk($result, 'Value created');

        $row = $this->assertOnlyPresetAdded($presetsBefore);
        self::assertSame(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, $row['type']);
        self::assertSame(1, (int)$row['userId']);
        self::assertSame(5, (int)$row['priority']);
        self::assertSame(sha1('account.password'.'1'.'0'.'0'.'5'), $row['hash']);
        $id = (int)$row['id'];
        $password = $this->getItemPresetModel($id)->hydrate(Password::class);

        self::assertInstanceOf(Password::class, $password);
        self::assertSame(16, $password->getLength());
        self::assertTrue($password->isUseNumbers());
        self::assertTrue($password->isUseLetters());
        self::assertTrue($password->isUseSymbols());
        self::assertSame(10 * Password::EXPIRE_TIME_MULTIPLIER, $password->getExpireTime());

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('create.itemPreset', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Value created' . PHP_EOL . 'Type: account.password' . PHP_EOL . 'ID: ' . $id, $event['description']);

        $presetsAfter = [...$presetsBefore, $row];
        $duplicate = $this->dispatch('post', $route, [], ['length' => '24'] + $fields, $overrides);
        self::assertSame(200, $duplicate['code']);
        $error = $this->assertJsonDenied($duplicate, 'Integrity constraint');
        self::assertEqualsCanonicalizing(['status', 'description', 'data'], array_keys($error));
        self::assertIsString($error['data']);
        self::assertNotSame('', $error['data']);
        self::assertSame($presetsAfter, $this->readPresetRows());
        self::assertSame($auditAfter, $readAudit());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function permissionCreatePersistsDataAndHash(): void
    {
        $presetsBefore = $this->readPresetRows();
        $result = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
                'user_id' => '1',
                'priority' => '6',
                'users_view' => ['2'],
                'users_edit' => ['3'],
                'user_groups_view' => ['1'],
                'user_groups_edit' => ['2'],
            ]
        );

        $this->assertJsonOk($result, 'Value created');

        $row = $this->assertOnlyPresetAdded($presetsBefore);
        self::assertSame(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION, $row['type']);
        self::assertSame(1, (int)$row['userId']);
        self::assertSame(6, (int)$row['priority']);
        self::assertSame(sha1('account.permission'.'1'.'0'.'0'.'6'), $row['hash']);
        $permission = $this->getItemPresetModel((int)$row['id'])->hydrate(AccountPermission::class);

        self::assertInstanceOf(AccountPermission::class, $permission);
        self::assertSame([2], $permission->getUsersView());
        self::assertSame([3], $permission->getUsersEdit());
        self::assertSame([1], $permission->getUserGroupsView());
        self::assertSame([2], $permission->getUserGroupsEdit());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function passwordEditFormLoadsSeededPreset(): void
    {
        $result = $this->dispatch('get', 'itemPreset/edit/'.$this->passwordPresetId);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('name="length"', $html);
        self::assertStringContainsString('value="12"', $html);
        self::assertStringContainsString('value="7"', $html);
        self::assertStringContainsString('itemPreset/saveEdit/'.$this->passwordPresetId, $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function permissionEditFormLoadsSeededPreset(): void
    {
        $result = $this->dispatch('get', 'itemPreset/edit/'.$this->permissionPresetId);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('name="users_view[]"', $html);
        self::assertStringContainsString('value="7"', $html);
        self::assertStringContainsString('value="2"', $html);
        self::assertStringContainsString('itemPreset/saveEdit/'.$this->permissionPresetId, $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function passwordEditPersistsDataAndHash(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD;
        $id = $this->passwordPresetId;
        $route = 'itemPreset/saveEdit/'.$id;
        $overrides = $this->eventLogOverrides('edit.itemPreset');
        $fields = [
            'type' => $type,
            'user_id' => '2',
            'priority' => '8',
            'length' => '20',
            'use_letters_enabled' => '1',
            'expire_time' => '15',
            'regex' => '^[A-Z]+$',
        ];
        $this->seedItemPreset($type, 2, null, null, 9, new Password(length: 24));
        $pdo = getDbHandler()->getConnection();
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.itemPreset' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $presetsBefore = $this->readPresetRows();
        $auditBefore = $readAudit();

        $duplicate = $this->dispatch('post', $route, [], ['priority' => '9'] + $fields, $overrides);
        self::assertSame(200, $duplicate['code']);
        $error = $this->assertJsonDenied($duplicate, 'Integrity constraint');
        self::assertEqualsCanonicalizing(['status', 'description', 'data'], array_keys($error));
        self::assertIsString($error['data']);
        self::assertNotSame('', $error['data']);
        self::assertSame($presetsBefore, $this->readPresetRows());
        self::assertSame($auditBefore, $readAudit());

        $result = $this->dispatch('post', $route, [], $fields, $overrides);
        $this->assertJsonOk($result, 'Value updated');

        $row = $this->assertOnlyPresetUpdated($presetsBefore, $id);
        self::assertSame($type, $row['type']);
        self::assertSame(2, (int)$row['userId']);
        self::assertSame(8, (int)$row['priority']);
        self::assertSame(sha1('account.password'.'2'.'0'.'0'.'8'), $row['hash']);
        $password = $this->getItemPresetModel($id)->hydrate(Password::class);
        self::assertInstanceOf(Password::class, $password);
        self::assertSame(20, $password->getLength());
        self::assertTrue($password->isUseLetters());
        self::assertFalse($password->isUseNumbers());
        self::assertSame('^[A-Z]+$', $password->getRegex());
        self::assertSame(15 * Password::EXPIRE_TIME_MULTIPLIER, $password->getExpireTime());

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('edit.itemPreset', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame(
            'Value updated' . PHP_EOL . 'Type: account.password' . PHP_EOL . 'ID: ' . $id,
            $event['description']
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function permissionEditPersistsDataAndHash(): void
    {
        $presetsBefore = $this->readPresetRows();
        $id = $this->permissionPresetId;
        $result = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$id,
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
                'user_id' => '3',
                'priority' => '8',
                'users_view' => ['4'],
                'users_edit' => ['5'],
                'user_groups_view' => ['2'],
                'user_groups_edit' => ['3'],
            ]
        );

        $this->assertJsonOk($result, 'Value updated');

        $row = $this->assertOnlyPresetUpdated($presetsBefore, $id);
        self::assertSame(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION, $row['type']);
        self::assertSame(3, (int)$row['userId']);
        self::assertSame(8, (int)$row['priority']);
        self::assertSame(sha1('account.permission'.'3'.'0'.'0'.'8'), $row['hash']);
        $permission = $this->getItemPresetModel($id)->hydrate(AccountPermission::class);

        self::assertInstanceOf(AccountPermission::class, $permission);
        self::assertSame([4], $permission->getUsersView());
        self::assertSame([5], $permission->getUsersEdit());
        self::assertSame([2], $permission->getUserGroupsView());
        self::assertSame([3], $permission->getUserGroupsEdit());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function createIsDeniedWithoutPresetCreateAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_CREATE)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveCreateIsDeniedWithoutPresetCreateAccessAndDoesNotMutateData(): void
    {
        $before = (int)$this->fetchValue('SELECT COUNT(*) FROM ItemPreset');

        $result = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '1',
                'priority' => '9',
                'length' => '30',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_CREATE)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        self::assertSame($before, (int)$this->fetchValue('SELECT COUNT(*) FROM ItemPreset'));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editIsDeniedWithoutPresetEditAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'itemPreset/edit/'.$this->passwordPresetId,
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function saveEditIsDeniedWithoutPresetEditAccessAndDoesNotMutateData(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$this->passwordPresetId,
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '2',
                'priority' => '7',
                'length' => '99',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        $password = $this->getItemPresetModel($this->passwordPresetId)->hydrate(Password::class);

        self::assertInstanceOf(Password::class, $password);
        self::assertSame(12, $password->getLength());
    }

    private function assertOnlyPresetUpdated(array $before, int $id): array
    {
        $before = array_column($before, null, 'id');
        $after = array_column($this->readPresetRows(), null, 'id');
        self::assertArrayHasKey($id, $before);
        self::assertArrayHasKey($id, $after);
        $updated = $after[$id];
        unset($before[$id], $after[$id]);
        self::assertSame($before, $after);

        return $updated;
    }
}
