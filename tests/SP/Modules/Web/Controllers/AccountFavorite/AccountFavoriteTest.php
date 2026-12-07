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

namespace SP\Tests\Modules\Web\Controllers\AccountFavorite;

use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\AccountToFavoriteService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\IntegrationTestCase;

use function DI\autowire;
use function DI\get;

/**
 * Class AccountFavoriteTest
 */
#[Group('integration')]
class AccountFavoriteTest extends IntegrationTestCase
{
    public static function unauthenticatedFavoriteActions(): array
    {
        return [
            'anonymous mark' => ['mark', false],
            'incomplete mark' => ['mark', true],
            'anonymous unmark' => ['unmark', false],
            'incomplete unmark' => ['unmark', true],
        ];
    }

    #[Test]
    #[DataProvider('unauthenticatedFavoriteActions')]
    public function rejectsFavoriteWriteWithoutCompletedAuthentication(string $action, bool $loggedIn): void
    {
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => $loggedIn,
            'getAuthCompleted' => false,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $service = $this->createMock(AccountToFavoriteService::class);
        $service->expects(self::never())->method('add');
        $service->expects(self::never())->method('delete');
        $response = $this->dispatchFavorite($action, [
            Context::class => $context,
            SessionContext::class => $context,
            AccountToFavoriteService::class => $service,
        ]);

        self::assertSame(200, $response->code());
        self::assertSame(
            ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []],
            json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public static function favoriteAuthorizationCases(): iterable
    {
        foreach (['mark' => 'Favorite added', 'unmark' => 'Favorite deleted'] as $action => $success) {
            yield "$action allowed with account view access" => [$action, true, true, true, $success];
            yield "$action denied by profile" => [$action, false, true, true, "You don't have permission to access this page"];
            yield "$action denied for nonvisible account" => [$action, true, false, false, "You don't have permission to access this account"];
            yield "$action denied by account ACL" => [$action, true, true, false, "You don't have permission to access this account"];
        }
    }

    #[Test]
    #[DataProvider('favoriteAuthorizationCases')]
    public function requiresActionPermissionAndTargetAccountAccess(
        string $action,
        bool $viewProfile,
        bool $visible,
        bool $canView,
        string $description
    ): void {
        $user = $this->getUserDataDto()->mutate(['id' => 42]);
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $user,
            'getUserProfile' => new ProfileData(['accView' => $viewProfile, 'accGlobalSearch' => true]),
        ]);
        $target = $this->accountFixture();
        $target->expects($viewProfile ? self::once() : self::never())
            ->method('isVisible')->with(100, false)->willReturn($visible);
        $accountAcl = $this->createMock(AccountAclService::class);
        $accountAcl->expects($viewProfile && $visible ? self::once() : self::never())->method('getAcl')
            ->with(
                AclActionsInterface::ACCOUNT_VIEW,
                self::callback(static fn(AccountAclDto $account): bool => $account->getAccountId() === 100)
            )
            ->willReturn((new AccountPermission(AclActionsInterface::ACCOUNT_VIEW))
                ->setCompiledAccountAccess(true)->setResultView($canView));
        $allowed = $viewProfile && $visible && $canView;
        $service = $this->createMock(AccountToFavoriteService::class);
        $service->expects($allowed && $action === 'mark' ? self::once() : self::never())
            ->method('add')->with(100, 42)->willReturn(1);
        $service->expects($allowed && $action === 'unmark' ? self::once() : self::never())
            ->method('delete')->with(100, 42)->willReturn(true);

        $response = $this->dispatchFavorite($action, [
            Context::class => $context,
            SessionContext::class => $context,
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            AccountService::class => $target,
            AccountAclService::class => $accountAcl,
            AccountToFavoriteService::class => $service,
        ]);

        self::assertSame($allowed ? 200 : 403, $response->code());
        self::assertSame(
            [
                'status' => $allowed ? 'OK' : 'ERROR',
                'description' => $description,
                'data' => $allowed ? null : 'Please contact to the administrator',
            ],
            json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function dispatchFavorite(string $action, array $overrides): Response
    {
        $response = new Response();
        $container = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'accountFavorite/' . $action . '/100'],
                ['isAjax' => '1'],
                [],
                ['HTTP_ACCEPT' => 'application/json']
            ),
            $overrides + [Response::class => $response]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        return $response;
    }

    private function accountFixture(): AccountService&MockObject
    {
        $account = $this->createMock(AccountService::class);
        $account->method('getByIdEnriched')->willReturn(new AccountView(['id' => 100, 'userId' => 42, 'userGroupId' => 1]));
        $account->method('withUsers')->willReturnArgument(0);
        $account->method('withUserGroups')->willReturnArgument(0);

        return $account;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function testMarkAction()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'accountFavorite/mark/100']),
            [AccountService::class => $this->permittedAccountFixture()]
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Favorite added","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function testUnmarkAction()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'accountFavorite/unmark/100']),
            [AccountService::class => $this->permittedAccountFixture()]
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Favorite deleted","data":null}');
    }

    private function permittedAccountFixture(): AccountService
    {
        $account = $this->accountFixture();
        $account->expects(self::once())->method('isVisible')->willReturn(true);

        return $account;
    }
}
