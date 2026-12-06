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

use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Core\Crypt\Csrf;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for the user group area.
 */
#[Group('integration')]
final class UserGroupDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';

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
        $pdo = getDbHandler()->getConnection();
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic group field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::GROUP]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, 1, ?, ?)');
        $field->execute([AclActionsInterface::GROUP, $definitionId, 'Original group field']);

        $readGroups = static fn(): array => $pdo->query('SELECT id, name, description FROM UserGroup ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readMemberships = static fn(): array => $pdo->query('SELECT userGroupId, userId FROM UserToUserGroup ORDER BY userGroupId, userId')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readFields = static fn(): array => $pdo->query(
            'SELECT itemId, definitionId, data FROM CustomFieldData WHERE moduleId = ' . AclActionsInterface::GROUP
            . ' ORDER BY itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.userGroup' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $readState = static fn(): array => [$readGroups(), $readMemberships(), $readFields(), $readEvents()];
        $before = $readState();

        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['edit.userGroup'],
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $administrator = $this->getUserDataDto();
        $adminContext = $this->buildEditContext($administrator, $csrf);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $headers = $ajax + ['HTTP_X_CSRF' => $csrf];
        $sessionError = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $csrfError = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];
        $denied = ['status' => 'ERROR', 'description' => self::DENIED_MESSAGE, 'data' => null];
        $route = 'userGroup/saveEdit/1';
        $fields = [
            'name' => 'DB Group',
            'description' => 'Updated by integration test',
            'users' => ['3'],
            'customfield' => [$definitionId => 'Updated group field'],
        ];

        foreach ([
            'anonymous' => [$anonymous, $headers, 200, $sessionError],
            'incomplete authentication' => [$this->buildEditContext($administrator, $csrf, false), $headers, 200, $sessionError],
            'missing management permission' => [
                $this->buildEditContext($administrator->mutate(['isAdminApp' => false, 'isAdminAcc' => false]), $csrf),
                $headers, 200, $denied,
            ],
            'missing CSRF' => [$adminContext, $ajax, 500, $csrfError],
            'invalid CSRF' => [$adminContext, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $csrfError],
        ] as $case => [$context, $requestHeaders, $status, $expected]) {
            $result = $this->dispatch('post', $route, [], $fields, $overrides + [Context::class => $context], $requestHeaders);
            self::assertSame($status, $result['code'], $case);
            self::assertSame($expected, $this->decodeJson($result['body']), $case);
            self::assertSame($before, $readState(), $case);
        }

        $overrides[Context::class] = $adminContext;
        $rejected = $this->dispatch('post', $route, [], ['name' => ''] + $fields, $overrides, $headers);
        self::assertSame(200, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'A group name is needed', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($before, $readState());

        $response = new Response();
        $saved = $this->dispatch('post', $route, [], $fields, $overrides + [Response::class => $response], $headers);
        self::assertSame(200, $saved['code']);
        self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'));
        self::assertSame(['status' => 'OK', 'description' => 'Group updated', 'data' => null], $this->decodeJson($saved['body']));

        [$groups, $memberships, $fieldsAfter, $eventsAfter] = $readState();
        self::assertSame(['id' => 1, 'name' => 'DB Group', 'description' => 'Updated by integration test'], $groups[0]);
        self::assertSame(array_slice($before[0], 1), array_slice($groups, 1));
        self::assertSame(['userGroupId' => 1, 'userId' => 3], $memberships[0]);
        self::assertSame(array_slice($before[1], 1), array_slice($memberships, 1));
        self::assertSame([['itemId' => 1, 'definitionId' => $definitionId, 'data' => 'Updated group field']], $fieldsAfter);
        self::assertCount(count($before[3]) + 1, $eventsAfter);
        self::assertSame($before[3], array_slice($eventsAfter, 0, -1));
        $event = $eventsAfter[count($before[3])];
        self::assertSame('edit.userGroup', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame(implode(PHP_EOL, ['Group updated', 'Name: DB Group']), $event['description']);
    }

    private function buildEditContext(UserDto $user, string $csrf, bool $authCompleted = true): SessionContext
    {
        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn($authCompleted);
        $context->method('getUserData')->willReturn($user);
        $context->method('getUserProfile')->willReturn(new ProfileData());
        $context->method('getCSRF')->willReturn($csrf);

        return $context;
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
