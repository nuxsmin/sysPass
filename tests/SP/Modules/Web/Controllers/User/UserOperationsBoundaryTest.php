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

namespace SP\Tests\Modules\Web\Controllers\User;

use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SP\Core\Acl\Acl;
use SP\Core\Bootstrap\Path;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\PublicLinkService;
use SP\Domain\Auth\Ports\AuthTokenService;
use SP\Domain\Category\Ports\CategoryService;
use SP\Domain\Client\Ports\ClientService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\Tag\Ports\TagService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Exceptions\UserUpdateException;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Models\UserProfile;
use SP\Domain\User\Ports\UserGroupService;
use SP\Domain\User\Ports\UserProfileService;
use SP\Domain\User\Ports\UserService;
use SP\Infrastructure\File\FileSystem;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\decorate;
use function DI\factory;

/**
 * Boundary & HTTP dispatch characterization tests for Identity, UserSettings, AccessManager, and Items/* controllers:
 * - Anonymous & incomplete-session rejection across User, UserGroup, UserProfile, UserSettings, AccessManager, Items/*
 * - Real Acl gating on User/UserGroup/UserProfile vs self USER_EDIT_PASS exception in Acl::checkUserAccess
 * - User\DeleteController bypassing UserForm::checkDelete() (allows self-deletion and empty batch [])
 * - Delegated user edits enforce stored user-management permissions
 * - UserForm::checkCommon() skipping name/login/email checks when isLdap=1
 * - Demo user edit protection and User Edit error responses
 * - UserSettingsGeneral/SaveController accepting invalid theme/locale & non-positive resultsPerPage
 * - Items/* controllers lacking ACL checks (categories, clients, tags, accountsUser) while invalidating
 *   expired sessions under NO_SESSION_ACTIVITY
 */
#[Group('integration')]
final class UserOperationsBoundaryTest extends IntegrationTestCase
{
    private const USER_WRITE_CSRF = 'v2.synthetic-user-write-token';

    private bool $sessionLoggedIn = true;
    private bool $sessionAuthCompleted = true;
    private ?UserDto $sessionUser = null;
    private ?ProfileData $sessionProfile = null;
    private int $sessionLastActivity = 0;
    private ?int $sessionTimeout = null;
    private array $configOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionLoggedIn = true;
        $this->sessionAuthCompleted = true;
        $this->sessionUser = $this->makeUserDto(1, false);
        $this->sessionProfile = (new ProfileData())
            ->setMgmUsers(true)
            ->setMgmGroups(true)
            ->setMgmProfiles(true);
        $this->sessionLastActivity = time();
        $this->sessionTimeout = 3600;
        $this->configOverrides = [
            'isDemoEnabled' => false,
            'getAccountCount' => 10,
            'getSessionTimeout' => 3600,
        ];
    }

    public static function passwordChangeAuthorizationCases(): array
    {
        $token = self::USER_WRITE_CSRF;
        $sessionError = 'Session not started or timed out';
        $tokenError = 'Invalid request token';

        return [
            'anonymous' => ['anonymous', true, 2, $token, 200, 10, $sessionError],
            'incomplete authentication' => ['incomplete', true, 2, $token, 200, 10, $sessionError],
            'expired' => ['expired', true, 2, $token, 200, 10, $sessionError],
            'missing request token' => ['active', true, 2, null, 500, 'ERROR', $tokenError],
            'invalid request token' => ['active', true, 2, 'v2.synthetic-invalid-token', 500, 'ERROR', $tokenError],
            'unprivileged cross-user change' => ['active', false, 2, $token, 200, 'ERROR', "You don't have permission to do this operation"],
            'self change' => ['active', false, 25, $token, 200, 'OK', 'Password updated'],
            'manager cross-user change' => ['active', true, 2, $token, 200, 'OK', 'Password updated'],
        ];
    }

    #[Test]
    #[DataProvider('passwordChangeAuthorizationCases')]
    public function passwordChangeEnforcesSessionTokenAndTargetAuthorization(
        string $session,
        bool $manageUsers,
        int $targetId,
        ?string $requestToken,
        int $code,
        int|string $status,
        string $description
    ): void {
        $this->sessionUser = $this->makeUserDto(25, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);
        $this->sessionLoggedIn = $session !== 'anonymous';
        $this->sessionAuthCompleted = $session !== 'anonymous' && $session !== 'incomplete';
        if ($session === 'expired') {
            $this->sessionLastActivity = 1;
        }

        $candidate = 'SyntheticAuthorizedPass4!';
        $userService = $this->createMock(UserService::class);
        if ($status === 'OK') {
            $userService->expects(self::once())->method('updatePass')->with($targetId, $candidate);
        } else {
            $userService->expects(self::never())->method('updatePass');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($requestToken !== null) {
            $server['HTTP_X_CSRF'] = $requestToken;
        }
        $result = $this->dispatchWeb(
            'post',
            'user/saveEditPass/' . $targetId,
            ['password' => $candidate, 'password_repeat' => $candidate],
            [UserService::class => $userService],
            $server,
            self::USER_WRITE_CSRF
        );

        $expected = ['status' => $status, 'description' => $description, 'data' => null];
        if ($status === 10) {
            $expected['data'] = [];
            $expected['messages'] = [];
        }
        self::assertSame($code, $result['code']);
        self::assertSame($expected, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public static function userEditRejectionCases(): array
    {
        return self::deniedUserWriteCases() + [
            'manager submits without a name' => ['active', true, self::USER_WRITE_CSRF, 200, 'ERROR', 'An username is needed', false],
        ];
    }

    private static function deniedUserWriteCases(): array
    {
        $token = self::USER_WRITE_CSRF;
        $sessionError = 'Session not started or timed out';
        $tokenError = 'Invalid request token';

        return [
            'anonymous' => ['anonymous', true, $token, 200, 10, $sessionError],
            'incomplete authentication' => ['incomplete', true, $token, 200, 10, $sessionError],
            'expired' => ['expired', true, $token, 200, 10, $sessionError],
            'missing request token' => ['active', true, null, 500, 'ERROR', $tokenError],
            'invalid request token' => ['active', true, 'v2.synthetic-invalid-token', 500, 'ERROR', $tokenError],
            'unprivileged user' => ['active', false, $token, 200, 'ERROR', "You don't have permission to do this operation"],
        ];
    }

    #[Test]
    #[DataProvider('userEditRejectionCases')]
    public function userEditRejectsInvalidSessionTokenPermissionOrInput(
        string $session,
        bool $manageUsers,
        ?string $requestToken,
        int $code,
        int|string $status,
        string $description,
        bool $includeName = true
    ): void {
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);
        $this->sessionLoggedIn = $session !== 'anonymous';
        $this->sessionAuthCompleted = $session !== 'anonymous' && $session !== 'incomplete';
        if ($session === 'expired') {
            $this->sessionLastActivity = 1;
        }

        $userService = $this->createMock(UserService::class);
        if ($manageUsers) {
            $userService->expects(self::never())->method('update');
        } else {
            $userService->expects(self::once())->method('update')
                ->with(self::isInstanceOf(User::class), true, $this->sessionUser->id)
                ->willThrowException(UserUpdateException::editDenied());
        }

        $post = $manageUsers ? [
            'login' => 'synthetic_user',
            'email' => 'synthetic@example.test',
            'usergroup_id' => '2',
            'userprofile_id' => '2',
        ] : [];
        if ($includeName) {
            $post['name'] = 'Synthetic User';
        }
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($requestToken !== null) {
            $server['HTTP_X_CSRF'] = $requestToken;
        }
        $result = $this->dispatchWeb(
            'post',
            'user/saveEdit/3',
            $post,
            [UserService::class => $userService],
            $server,
            self::USER_WRITE_CSRF
        );

        $expected = ['status' => $status, 'description' => $description, 'data' => null];
        if ($status === 10) {
            $expected['data'] = [];
            $expected['messages'] = [];
        }
        self::assertSame($code, $result['code']);
        self::assertSame($expected, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public static function identityAndItemsRoutesProvider(): array
    {
        return [
            'accessManager/index' => ['get', 'accessManager/index'],
            'user/search' => ['get', 'user/search'],
            'user/create' => ['get', 'user/create'],
            'user/edit/2' => ['get', 'user/edit/2'],
            'user/editPass/2' => ['get', 'user/editPass/2'],
            'user/saveCreate' => ['post', 'user/saveCreate'],
            'user/saveEdit/2' => ['post', 'user/saveEdit/2'],
            'user/saveEditPass/2' => ['post', 'user/saveEditPass/2'],
            'user/delete/2' => ['post', 'user/delete/2'],
            'user/delete' => ['post', 'user/delete'],
            'userGroup/create' => ['get', 'userGroup/create'],
            'userGroup/search' => ['get', 'userGroup/search'],
            'userGroup/view/2' => ['get', 'userGroup/view/2'],
            'userGroup/delete/2' => ['post', 'userGroup/delete/2'],
            'userProfile/create' => ['get', 'userProfile/create'],
            'userProfile/search' => ['get', 'userProfile/search'],
            'userProfile/view/2' => ['get', 'userProfile/view/2'],
            'userProfile/delete/2' => ['post', 'userProfile/delete/2'],
            'userSettingsManager/index' => ['get', 'userSettingsManager/index'],
            'userSettingsGeneral/save' => ['post', 'userSettingsGeneral/save'],
            'items/categories' => ['get', 'items/categories'],
            'items/clients' => ['get', 'items/clients'],
            'items/tags' => ['get', 'items/tags'],
            'items/accountsUser' => ['get', 'items/accountsUser'],
            'items/notifications' => ['get', 'items/notifications'],
        ];
    }

    #[Test]
    #[DataProvider('identityAndItemsRoutesProvider')]
    public function anonymousAndIncompleteSessionsAreBlockedAcrossIdentityAndItemsRoutes(
        string $method,
        string $route
    ): void {
        foreach ([false, true] as $loggedIn) {
            $this->sessionLoggedIn = $loggedIn;
            $this->sessionAuthCompleted = false;

            $userService = $this->createMock(UserService::class);
            $userService->expects(self::never())->method('updatePreferencesById');
            $userService->expects(self::never())->method('create');
            $userService->expects(self::never())->method('delete');

            $categoryService = $this->createMock(CategoryService::class);
            $categoryService->expects(self::never())->method('getAll');

            $result = $this->dispatchWeb($method, $route, [], [
                UserService::class => $userService,
                CategoryService::class => $categoryService,
            ]);

            self::assertSame('', $result['body']);
        }
    }

    #[Test]
    #[DataProvider('userSearchAccessCases')]
    public function userSearchRejectsSessionsWithoutAccess(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageUsers,
        array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);

        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'user/search',
            overrides: [UserService::class => $users],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame($expectedError, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public static function userSearchAccessCases(): array
    {
        $sessionError = [
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ];

        return [
            'anonymous' => [false, false, true, $sessionError],
            'incomplete session' => [true, false, true, $sessionError],
            'no user management grant' => [true, true, false, [
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ]],
        ];
    }

    #[Test]
    public function userSearchRendersTheReturnedUserForManageUsersProfile(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);
        $user = new User(['id' => 42, 'name' => 'Synthetic User', 'login' => 'synthetic-user']);
        $users = $this->createMock(UserService::class);
        $users->expects(self::once())
            ->method('search')
            ->with(new ItemSearchDto('synthetic', 2, 2))
            ->willReturn(QueryResult::withTotalNumRows([$user], 3));

        $result = $this->dispatchWeb(
            'get',
            'user/search',
            overrides: [UserService::class => $users],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'synthetic', 'start' => '2', 'count' => '2']
        );

        self::assertSame(200, $result['code']);
        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);
        $rows = (new Crawler($html))->filterXPath('//tbody[@id="data-rows-tblUsers"]/tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('42', $rows->attr('data-item-id'));
        self::assertStringContainsString('Synthetic User', $rows->text());
        self::assertStringContainsString('synthetic-user', $rows->text());
    }

    #[Test]
    public function userGroupSearchRejectsProfileWithoutGroupManagement(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true)->setMgmGroups(false);
        $groups = $this->createMock(UserGroupService::class);
        $groups->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'userGroup/search',
            overrides: [UserGroupService::class => $groups],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame([
            'status' => 'ERROR',
            'description' => "You don't have permission to do this operation",
            'data' => null,
        ], json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function userGroupSearchRendersTheReturnedGroupForManageGroupsProfile(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmGroups(true);
        $group = new UserGroup(['id' => 42, 'name' => 'Synthetic Group', 'description' => 'Synthetic description']);
        $groups = $this->createMock(UserGroupService::class);
        $groups->expects(self::once())
            ->method('search')
            ->with(new ItemSearchDto('synthetic', 2, 2))
            ->willReturn(QueryResult::withTotalNumRows([$group], 3));

        $result = $this->dispatchWeb(
            'get',
            'userGroup/search',
            overrides: [UserGroupService::class => $groups],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'synthetic', 'start' => '2', 'count' => '2']
        );

        self::assertSame(200, $result['code']);
        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);
        $rows = (new Crawler($html))->filterXPath('//tbody[@id="data-rows-tblGroups"]/tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('42', $rows->attr('data-item-id'));
        self::assertStringContainsString('Synthetic Group', $rows->text());
        self::assertStringContainsString('Synthetic description', $rows->text());
    }

    #[Test]
    #[TestWith([false, false, false])]
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true])]
    public function userCreateFormEnforcesUserManagementPermission(
        bool $manageUsers,
        bool $appAdmin,
        bool $allowed
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);

        $groups = $this->createMock(UserGroupService::class);
        $groups->expects($allowed ? self::once() : self::never())->method('getAll')->willReturn([]);
        $response = $this->dispatchWeb('get', 'user/create', [], [
            UserService::class => $this->createStub(UserService::class),
            UserGroupService::class => $groups,
            UserProfileService::class => $this->createStub(UserProfileService::class),
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);

        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!$allowed) {
            self::assertSame([
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ], $body);

            return;
        }

        self::assertSame('OK', $body['status']);
        self::assertSame('', $body['description']);
        $form = (new Crawler($body['data']['html']))->filterXPath(
            '//form[@id="frmUsers" and @method="post" and @data-onsubmit="appMgmt/save"'
            . ' and @data-action-route="user/saveCreate"]'
        );
        self::assertCount(1, $form);
    }

    #[Test]
    #[TestWith(['anonymous'], 'anonymous')]
    #[TestWith(['incomplete'], 'incomplete authentication')]
    #[TestWith(['expired'], 'expired')]
    public function userPasswordFormRequiresAnActiveAuthenticatedSession(string $session): void
    {
        $this->sessionLoggedIn = $session !== 'anonymous';
        $this->sessionAuthCompleted = $session === 'expired';
        if ($session === 'expired') {
            $this->sessionLastActivity = 1;
        }

        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getById');
        $response = $this->dispatchWeb(
            'get',
            'user/editPass/2',
            overrides: [UserService::class => $users],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $response['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([false, false, 2, false], 'unprivileged cross-user')]
    #[TestWith([false, false, 25, true], 'unprivileged self')]
    #[TestWith([true, false, 2, true], 'delegated user manager')]
    #[TestWith([false, true, 2, true], 'application administrator')]
    public function userPasswordFormEnforcesTargetAuthorization(
        bool $manageUsers,
        bool $appAdmin,
        int $targetId,
        bool $allowed
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);

        $users = $this->createMock(UserService::class);
        if ($allowed) {
            $users->expects(self::once())->method('getById')->with($targetId)->willReturn(
                new User(['id' => $targetId, 'name' => 'Synthetic Target', 'login' => 'target_' . $targetId])
            );
        } else {
            $users->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'user/editPass/' . $targetId,
            overrides: [UserService::class => $users],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!$allowed) {
            self::assertSame([
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ], $body);

            return;
        }

        self::assertSame('OK', $body['status']);
        self::assertSame('', $body['description']);
        $form = (new Crawler($body['data']['html']))->filterXPath(
            '//div[@id="box-popup"]//form[@id="frmUpdUsrPass" and @method="post"'
            . ' and @data-onsubmit="user/savePassword" and @data-action-route="user/saveEditPass/' . $targetId . '"]'
        );
        self::assertCount(1, $form);
        self::assertStringContainsString('target_' . $targetId, $form->text());
        foreach (['password', 'password_repeat'] as $name) {
            self::assertCount(1, $form->filterXPath('.//input[@name="' . $name . '" and @type="password" and @required]'));
        }
    }

    #[Test]
    public function unprivilegedUserIsDeniedIdentityMutationsAndPermittedOnlySelfPasswordChange(): void
    {
        $this->sessionUser = $this->makeUserDto(25, false);
        $this->sessionProfile = new ProfileData();

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('delete');
        $userService->expects(self::once())->method('update')->with(self::isInstanceOf(User::class), true, 25)
            ->willThrowException(UserUpdateException::editDenied());
        $userService->expects(self::once())
            ->method('updatePass')
            ->with(25, 'NewSecret123!');

        foreach (
            [
                ['post', 'user/saveCreate'],
                ['post', 'user/saveEdit/25'],
                ['post', 'user/delete/2'],
                ['post', 'user/editPass/2'],
                ['post', 'user/saveEditPass/2'],
                ['post', 'userGroup/delete/2'],
                ['post', 'userProfile/delete/2'],
            ] as [$method, $route]
        ) {
            $post = $route === 'user/saveEdit/25' ? ['name' => 'Updated'] : [];
            $res = $this->dispatchWeb($method, $route, $post, [
                UserService::class => $userService,
            ]);
            $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $json['status'] ?? null, $route);
            self::assertSame('You don\'t have permission to do this operation', $json['description'] ?? null, $route);
        }

        // Self password change (id === 25) is permitted by Acl::USER_EDIT_PASS even with blank ProfileData
        $selfPassRes = $this->dispatchWeb('post', 'user/saveEditPass/25', [
            'password' => 'NewSecret123!',
            'password_repeat' => 'NewSecret123!',
        ], [
            UserService::class => $userService,
        ]);
        $selfPassJson = json_decode($selfPassRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $selfPassJson['status'] ?? null);
        self::assertSame('Password updated', $selfPassJson['description'] ?? null);
    }

    #[Test]
    public function userDeleteControllerBypassesSelfDeleteCheckAndAllowsEmptyBatch(): void
    {
        $this->sessionUser = $this->makeUserDto(25, false);
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('delete')->with(25);
        $userService->expects(self::once())->method('deleteByIdBatch')->with([])->willReturn(0);

        $customFieldData = $this->createStub(CustomFieldDataService::class);

        $selfDeleteRes = $this->dispatchWeb('post', 'user/delete/25', [], [
            UserService::class => $userService,
            CustomFieldDataService::class => $customFieldData,
        ]);
        $selfDeleteJson = json_decode($selfDeleteRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $selfDeleteJson['status'] ?? null);
        self::assertSame('User deleted', $selfDeleteJson['description'] ?? null);

        $emptyBatchRes = $this->dispatchWeb('post', 'user/delete', [], [
            UserService::class => $userService,
            CustomFieldDataService::class => $customFieldData,
        ]);
        $emptyBatchJson = json_decode($emptyBatchRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $emptyBatchJson['status'] ?? null);
        self::assertSame('Users deleted', $emptyBatchJson['description'] ?? null);
    }

    #[Test]
    public function nonAdminUserManagerCreateAcceptsAdminFlagsAndBypassesFieldsWithIsLdap(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false); // isAdminApp=false
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true);

        /** @var User|null $createdModel */
        $createdModel = null;
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
            ->method('create')
            ->willReturnCallback(static function (User $user) use (&$createdModel): int {
                $createdModel = $user;

                return 101;
            });
        $createRes = $this->dispatchWeb('post', 'user/saveCreate', [
            'isLdap' => '1',
            // name, login, email intentionally omitted — UserForm skips them when isLdap=1
            'usergroup_id' => '1',
            'userprofile_id' => '1',
            'adminapp_enabled' => '1',
            'adminacc_enabled' => '1',
            'password' => 'SecretPass1!',
            'password_repeat' => 'SecretPass1!',
        ], [
            UserService::class => $userService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);

        $createJson = json_decode($createRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $createJson['status'] ?? null);
        self::assertNotNull($createdModel);
        self::assertTrue($createdModel->isAdminApp());
        self::assertTrue($createdModel->isAdminAcc());
        self::assertTrue($createdModel->isLdap());
        self::assertNull($createdModel->getLogin());

    }

    #[Test]
    #[TestWith(['adminapp_enabled', '1'])]
    #[TestWith(['adminacc_enabled', '1'])]
    #[TestWith(['userprofile_id', '1'])]
    #[TestWith(['usergroup_id', '1'])]
    #[TestWith(['login', 'different-login'])]
    #[TestWith(['login_sso', 'different-sso'])]
    #[TestWith(['email', 'wrong@example.test'])]
    #[TestWith(['isLdap', '1'])]
    #[TestWith(['disabled', '1'])]
    #[TestWith(['changepass_enabled', '1'])]
    public function delegatedManagerCannotEditPrivilegedFields(string $field, string $value): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('update')->with(self::isInstanceOf(User::class), false, 30)
            ->willThrowException(UserUpdateException::securityFieldsDenied());

        $response = $this->dispatchWeb('post', 'user/saveEdit/30', [
            $field => $value,
            'name' => 'Updated ordinary name',
            'notes' => 'Updated ordinary notes',
            'login' => 'ordinary',
            'email' => 'ordinary@example.test',
            'usergroup_id' => '2',
            'userprofile_id' => '2',
        ], [UserService::class => $userService]);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $response['code']);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Only application administrators can change account security fields', $body['description']);
    }

    #[Test]
    public function administratorSessionDoesNotOverrideDeniedWrite(): void
    {
        $this->sessionUser = $this->makeUserDto(1, true);
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('update')->with(self::isInstanceOf(User::class), false, 1)
            ->willThrowException(UserUpdateException::securityFieldsDenied());

        $response = $this->dispatchWeb('post', 'user/saveEdit/30', [
            'name' => 'Normal User',
            'login' => 'normal',
            'email' => 'normal@example.test',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
        ], [UserService::class => $userService]);

        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Only application administrators can change account security fields', $body['description']);
    }

    #[Test]
    public function userEditFormRejectsExpiredSessionBeforeUserLookup(): void
    {
        $this->sessionLastActivity = 1;
        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getById');

        $response = $this->dispatchWeb(
            'get',
            'user/edit/30',
            overrides: [UserService::class => $users],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $response['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([false], 'stored profile lacks user management')]
    #[TestWith([true], 'stored administrator is disabled')]
    public function userEditFormRejectsStoredActorWithoutPermission(bool $disabled): void
    {
        $this->sessionUser = $this->makeUserDto(1, true);
        $users = $this->createMock(UserService::class);
        $users->expects(self::once())->method('getById')->with(1)->willReturn(new User([
            'id' => 1,
            'isAdminApp' => $disabled,
            'isDisabled' => $disabled,
            'userProfileId' => 3,
        ]));
        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate(new ProfileData()));

        $response = $this->dispatchWeb('get', 'user/edit/30', overrides: [
            UserService::class => $users,
            UserProfileService::class => $profiles,
        ]);

        self::assertSame(200, $response['code']);
        self::assertSame([
            'status' => 'ERROR',
            'description' => "You don't have permission to do this operation",
            'data' => null,
        ], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function userEditFormReflectsTheStoredRole(bool $sessionAdmin, bool $currentAdmin): void
    {
        $this->sessionUser = $this->makeUserDto(1, $sessionAdmin);
        $users = $this->createStub(UserService::class);
        $users->method('getById')->willReturnCallback(static fn(int $id): User => match ($id) {
            1 => new User(['id' => 1, 'isAdminApp' => $currentAdmin, 'userProfileId' => 3]),
            30 => new User(['id' => 30, 'name' => 'Example', 'login' => 'example', 'email' => 'example@example.test']),
        });

        $profiles = $this->createStub(UserProfileService::class);
        $profiles->method('getById')->willReturn((new UserProfile())->dehydrate((new ProfileData())->setMgmUsers(true)));
        $response = $this->dispatchWeb('get', 'user/edit/30', [], [
            UserService::class => $users,
            UserGroupService::class => $this->createStub(UserGroupService::class),
            UserProfileService::class => $profiles,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $response['code']);
        self::assertSame('OK', $body['status']);
        self::assertSame('', $body['description']);
        $form = (new Crawler($body['data']['html']))->filterXPath(
            '//form[@id="frmUsers" and @method="post" and @data-onsubmit="appMgmt/save"'
            . ' and @data-action-route="user/saveEdit/30"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath('.//input[@name="name" and @value="Example"]'));
        $login = $form->filterXPath('.//input[@name="login"]');
        self::assertCount((int)$currentAdmin, $login);
        if ($currentAdmin) {
            self::assertSame('example', $login->attr('value'));
        }
        self::assertCount((int)$currentAdmin, $form->filterXPath('.//input[@name="adminapp_enabled"]'));
    }

    #[Test]
    public function delegatedManagerCanEditOrdinaryUserDetails(): void
    {
        $this->sessionUser = $this->makeUserDto(30, false);
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('update')->with(self::callback(
            static fn(User $user): bool => $user->getId() === 31
                && $user->getName() === 'Updated ordinary name'
                && $user->getNotes() === 'Updated ordinary notes',
        ), true, 30);
        $response = $this->dispatchWeb('post', 'user/saveEdit/31', [
            'name' => 'Updated ordinary name',
            'notes' => 'Updated ordinary notes',
        ], [UserService::class => $userService]);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $body['status']);
    }

    #[Test]
    public function administratorCannotEditProtectedDemoUser(): void
    {
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('update');

        $this->sessionUser = $this->makeUserDto(1, true);
        $this->configOverrides['isDemoEnabled'] = true;
        $demoEditRes = $this->dispatchWeb('post', 'user/saveEdit/2', [
            'name' => 'Demo User',
            'login' => 'demo',
            'email' => 'demo@example.com',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
        ], [
            UserService::class => $userService,
        ]);
        self::assertSame(200, $demoEditRes['code']);
        $body = json_decode($demoEditRes['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $body['status']);
        self::assertSame('Ey, this is a DEMO!!', $body['description']);
    }

    #[Test]
    public function userEditReturnsAnErrorWhenTheTransactionRollsBack(): void
    {
        $this->sessionUser = $this->makeUserDto(1, true);
        $throwingService = $this->createStub(UserService::class);
        $throwingService->method('update')->willThrowException(new RuntimeException('boom'));
        $runtimeErrRes = $this->dispatchWeb('post', 'user/saveEdit/30', [
            'name' => 'Normal User',
            'login' => 'normal',
            'email' => 'normal@example.com',
            'usergroup_id' => '1',
            'userprofile_id' => '1',
        ], [
            UserService::class => $throwingService,
        ]);
        self::assertSame(200, $runtimeErrRes['code']);
        self::assertSame(
            '{"status":"ERROR","description":"Rollback","data":null}',
            $runtimeErrRes['body']
        );
    }

    #[Test]
    public function userSettingsGeneralAcceptsUnvalidatedThemeLangAndNonPositiveResultsPerPage(): void
    {
        $this->sessionUser = $this->makeUserDto(42, false);
        $this->sessionProfile = new ProfileData();

        /** @var UserPreferences|null $capturedPrefs */
        $capturedPrefs = null;
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
            ->method('updatePreferencesById')
            ->with(
                42,
                self::callback(static function (UserPreferences $prefs) use (&$capturedPrefs): bool {
                    $capturedPrefs = $prefs;

                    return true;
                })
            );

        $res = $this->dispatchWeb('post', 'userSettingsGeneral/save', [
            'usertheme' => '../../nonexistent-theme',
            'userlang' => 'xx_INVALID',
            'resultsperpage' => '-5',
        ], [
            UserService::class => $userService,
        ]);

        self::assertSame(200, $res['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Preferences updated', 'data' => null],
            json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertNotNull($capturedPrefs);
        self::assertSame('../../nonexistent-theme', $capturedPrefs->getTheme());
        self::assertSame('xx_INVALID', $capturedPrefs->getLang());
        self::assertSame(-5, $capturedPrefs->getResultsPerPage());
    }

    #[Test]
    public function itemsEndpointsLackAclChecksOnActiveSessionAndRejectExpiredSessions(): void
    {
        $this->sessionUser = $this->makeUserDto(50, false);
        $this->sessionProfile = new ProfileData(); // zero permissions
        $this->sessionLastActivity = time();
        $this->sessionTimeout = 10;

        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::once())->method('getAll')->willReturn([]);

        $clientService = $this->createMock(ClientService::class);
        $clientService->expects(self::once())->method('getAllForUser')->willReturn([]);

        $tagService = $this->createMock(TagService::class);
        $tagService->expects(self::once())->method('getAll')->willReturn([]);

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::once())->method('getForUser')->willReturn([]);

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects(self::once())->method('getAllActiveForCurrentUser')->willReturn([]);

        $overrides = [
            CategoryService::class => $categoryService,
            ClientService::class => $clientService,
            TagService::class => $tagService,
            AccountService::class => $accountService,
            NotificationService::class => $notificationService,
        ];

        self::assertSame(200, $this->dispatchWeb('get', 'items/categories', [], $overrides)['code']);
        self::assertSame(200, $this->dispatchWeb('get', 'items/clients', [], $overrides)['code']);
        self::assertSame(200, $this->dispatchWeb('get', 'items/tags', [], $overrides)['code']);

        $accountsRes = $this->dispatchWeb('get', 'items/accountsUser', [], $overrides);
        $accountsJson = json_decode($accountsRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $accountsJson['status'] ?? null);
        self::assertSame([], $accountsJson['data'] ?? null);

        self::assertSame(200, $this->dispatchWeb('get', 'items/notifications', [], $overrides)['code']);

        // Expired session under NO_SESSION_ACTIVITY still triggers restart() and is rejected before service calls.
        $this->sessionLastActivity = 1;

        $expiredCategoryService = $this->createMock(CategoryService::class);
        $expiredCategoryService->expects(self::never())->method('getAll');

        $expiredClientService = $this->createMock(ClientService::class);
        $expiredClientService->expects(self::never())->method('getAllForUser');

        $expiredTagService = $this->createMock(TagService::class);
        $expiredTagService->expects(self::never())->method('getAll');

        $expiredAccountService = $this->createMock(AccountService::class);
        $expiredAccountService->expects(self::never())->method('getForUser');

        $expiredNotificationService = $this->createMock(NotificationService::class);
        $expiredNotificationService->expects(self::never())->method('getAllActiveForCurrentUser');

        $expiredOverrides = [
            CategoryService::class => $expiredCategoryService,
            ClientService::class => $expiredClientService,
            TagService::class => $expiredTagService,
            AccountService::class => $expiredAccountService,
            NotificationService::class => $expiredNotificationService,
        ];

        foreach ([
            'items/categories',
            'items/clients',
            'items/tags',
            'items/accountsUser',
            'items/notifications',
        ] as $route) {
            $expiredRes = $this->dispatchWeb('get', $route, [], $expiredOverrides);
            self::assertSame(302, $expiredRes['code'], $route);
            self::assertSame('', $expiredRes['body'], $route);
        }
    }

    #[Test]
    public function accessManagerReturnsOkWithNoPermissionsAndRendersEmptyContainer(): void
    {
        $this->sessionUser = $this->makeUserDto(50, false);
        $this->sessionProfile = new ProfileData();

        $accessRes = $this->dispatchWeb('get', 'accessManager/index');
        self::assertSame(200, $accessRes['code']);
        self::assertStringNotContainsString('tblUsers', $accessRes['body']);
        self::assertStringNotContainsString('tblUserGroups', $accessRes['body']);
        self::assertStringNotContainsString('tblUserProfiles', $accessRes['body']);
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete session')]
    public function userSettingsManagerIndexRequiresCompletedSession(bool $loggedIn): void
    {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = false;

        $response = $this->dispatchWeb('get', 'userSettingsManager/index', server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        self::assertSame(200, $response['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([false, false, 24], 'ordinary user without grants')]
    #[TestWith([true, false, 36], 'account administrator')]
    #[TestWith([false, true, 48], 'application administrator')]
    public function userSettingsManagerIndexRendersCurrentUserPreferences(
        bool $accountAdmin,
        bool $appAdmin,
        int $resultsPerPage
    ): void {
        $this->sessionProfile = new ProfileData();
        $this->sessionUser = new UserDto(
            id: 50,
            login: 'user_50',
            isAdminApp: $appAdmin,
            isAdminAcc: $accountAdmin,
            preferences: new UserPreferences(['resultsPerPage' => $resultsPerPage])
        );

        $response = $this->dispatchWeb(
            'get',
            'userSettingsManager/index',
            server: [
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => self::USER_WRITE_CSRF,
            ],
            sessionCsrf: self::USER_WRITE_CSRF
        );

        self::assertSame(200, $response['code']);
        $form = (new Crawler($response['body']))->filterXPath(
            '//form[@id="frmPreferences" and @data-action-route="userSettingsGeneral/save"]'
        );
        self::assertCount(1, $form);
        self::assertSame((string)$resultsPerPage, $form->filterXPath('.//input[@id="resultsperpage"]')->attr('value'));
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->configOverrides);
    }

    private function makeUserDto(int $id, bool $isAdminApp): UserDto
    {
        return new UserDto(
            id: $id,
            login: 'user_' . $id,
            userGroupId: 1,
            userGroupName: 'Admins',
            userProfileId: 1,
            isAdminApp: $isAdminApp,
            lastUpdateMPass: 1000
        );
    }

    public static function userCreateAuthorizationCases(): array
    {
        return self::deniedUserWriteCases() + [
            'active user manager' => ['active', true, self::USER_WRITE_CSRF, 200, 'OK', 'User added'],
            'application administrator' => ['active', false, self::USER_WRITE_CSRF, 200, 'OK', 'User added', true],
        ];
    }

    public static function groupCreateAuthorizationCases(): array
    {
        return self::deniedUserWriteCases() + [
            'active group manager' => ['active', true, self::USER_WRITE_CSRF, 200, 'OK', 'Group added'],
            'application administrator' => ['active', false, self::USER_WRITE_CSRF, 200, 'OK', 'Group added', true],
        ];
    }

    #[Test]
    #[DataProvider('groupCreateAuthorizationCases')]
    public function groupCreateEnforcesSessionTokenAndPermission(
        string $session,
        bool $manageGroups,
        ?string $requestToken,
        int $code,
        int|string $status,
        string $description,
        bool $appAdmin = false
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmGroups($manageGroups);
        $this->sessionLoggedIn = $session !== 'anonymous';
        $this->sessionAuthCompleted = $session !== 'anonymous' && $session !== 'incomplete';
        if ($session === 'expired') {
            $this->sessionLastActivity = 1;
        }

        $groupService = $this->createMock(UserGroupService::class);
        if ($status === 'OK') {
            $groupService->expects(self::once())->method('create')
                ->with(self::callback(static fn(UserGroup $group): bool => $group->getName() === 'Synthetic Group'))
                ->willReturn(101);
        } else {
            $groupService->expects(self::never())->method('create');
        }
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($requestToken !== null) {
            $server['HTTP_X_CSRF'] = $requestToken;
        }

        $result = $this->dispatchWeb(
            'post',
            'userGroup/saveCreate',
            ['name' => 'Synthetic Group', 'description' => 'Group authorization fixture', 'users' => ['2']],
            [UserGroupService::class => $groupService],
            $server,
            self::USER_WRITE_CSRF
        );

        $expected = ['status' => $status, 'description' => $description, 'data' => null];
        if ($status === 10) {
            $expected['data'] = [];
            $expected['messages'] = [];
        }
        self::assertSame($code, $result['code']);
        self::assertSame($expected, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('userCreateAuthorizationCases')]
    public function userCreateEnforcesSessionTokenAndPermission(
        string $session,
        bool $manageUsers,
        ?string $requestToken,
        int $code,
        int|string $status,
        string $description,
        bool $appAdmin = false
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers);
        $this->sessionLoggedIn = $session !== 'anonymous';
        $this->sessionAuthCompleted = $session !== 'anonymous' && $session !== 'incomplete';
        if ($session === 'expired') {
            $this->sessionLastActivity = 1;
        }

        $userService = $this->createMock(UserService::class);
        if ($status === 'OK') {
            $userService->expects(self::once())->method('create')
                ->with(self::callback(static fn(User $user): bool => $user->getLogin() === 'synthetic_create'))
                ->willReturn(101);
        } else {
            $userService->expects(self::never())->method('create');
        }
        $password = 'SyntheticCreatePass1!';
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($requestToken !== null) {
            $server['HTTP_X_CSRF'] = $requestToken;
        }
        $result = $this->dispatchWeb(
            'post',
            'user/saveCreate',
            [
                'name' => 'Synthetic User',
                'login' => 'synthetic_create',
                'email' => 'synthetic-create@example.test',
                'usergroup_id' => '2',
                'userprofile_id' => '2',
                'password' => $password,
                'password_repeat' => $password,
            ],
            [UserService::class => $userService],
            $server,
            self::USER_WRITE_CSRF
        );

        $expected = ['status' => $status, 'description' => $description, 'data' => null];
        if ($status === 10) {
            $expected['data'] = [];
            $expected['messages'] = [];
        }
        self::assertSame($code, $result['code']);
        self::assertSame($expected, json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([true, false, false, false])]
    #[TestWith([false, true, false, true])]
    #[TestWith([false, false, true, true])]
    public function userGroupCreateFormEnforcesGroupManagementPermission(
        bool $manageUsers,
        bool $manageGroups,
        bool $appAdmin,
        bool $allowed
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers)->setMgmGroups($manageGroups);

        $users = $this->createMock(UserService::class);
        $users->expects($allowed ? self::once() : self::never())
            ->method('getAll')
            ->willReturn([new User(['id' => 21, 'name' => 'Synthetic candidate', 'login' => 'candidate'])]);
        $response = $this->dispatchWeb('get', 'userGroup/create', [], [
            UserService::class => $users,
            UserGroupService::class => $this->createStub(UserGroupService::class),
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);

        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!$allowed) {
            self::assertSame([
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ], $body);

            return;
        }

        $html = $body['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $body);
        $form = (new Crawler($html))->filterXPath(
            '//form[@id="frmGroups" and @method="post" and @data-onsubmit="appMgmt/save"'
            . ' and @data-action-route="userGroup/saveCreate"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath(
            './/input[@name="name" and @type="text" and @value="" and @required and not(@disabled or @readonly)]'
        ));
        self::assertCount(1, $form->filterXPath(
            './/input[@name="description" and @value="" and not(@disabled or @readonly)]'
        ));
        $members = $form->filterXPath('.//select[@name="users[]" and @multiple and not(@disabled)]');
        self::assertCount(1, $members);
        self::assertCount(1, $members->filterXPath('.//option[@value="21"]'));
        self::assertCount(0, $members->filterXPath('.//option[@selected]'));
    }

    #[Test]
    #[TestWith([true, false, false, false], 'user manager without profile management')]
    #[TestWith([false, true, false, true], 'delegated profile manager')]
    #[TestWith([false, false, true, true], 'application administrator')]
    public function userProfileCreateFormEnforcesProfileManagementPermission(
        bool $manageUsers,
        bool $manageProfiles,
        bool $appAdmin,
        bool $allowed
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers)->setMgmProfiles($manageProfiles);

        $customFields = $this->createMock(CustomFieldDataService::class);
        $customFields->expects($allowed ? self::once() : self::never())->method('getBy')->willReturn([]);
        $response = $this->dispatchWeb('get', 'userProfile/create', [], [
            CustomFieldDataService::class => $customFields,
        ]);

        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!$allowed) {
            self::assertSame([
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ], $body);

            return;
        }

        $html = $body['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $body);
        $form = (new Crawler($html))->filterXPath(
            '//form[@id="frmProfile" and @method="post" and @data-onsubmit="appMgmt/save"'
            . ' and @data-action-route="userProfile/saveCreate"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath(
            './/input[@name="profile_name" and @type="text" and @value="" and @required and not(@disabled or @readonly)]'
        ));
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'authentication incomplete')]
    public function userProfileEditRequiresCompletedSession(bool $loggedIn): void
    {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = false;
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);

        $profiles = $this->createMock(UserProfileService::class);
        $profiles->expects(self::never())->method('getById');

        $response = $this->dispatchWeb('get', 'userProfile/edit/100', [], [
            UserProfileService::class => $profiles,
        ], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        self::assertSame(200, $response['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith([true, false, false, false], 'user manager without profile management')]
    #[TestWith([false, true, false, true], 'delegated profile manager')]
    #[TestWith([false, false, true, true], 'application administrator')]
    public function userProfileEditEnforcesProfileManagementPermission(
        bool $manageUsers,
        bool $manageProfiles,
        bool $appAdmin,
        bool $allowed
    ): void {
        $this->sessionUser = $this->makeUserDto(25, $appAdmin);
        $this->sessionProfile = (new ProfileData())->setMgmUsers($manageUsers)->setMgmProfiles($manageProfiles);

        $profiles = $this->createMock(UserProfileService::class);
        if ($allowed) {
            $profiles->expects(self::once())->method('getById')->with(100)
                ->willReturn(new UserProfile(['id' => 100, 'name' => 'Synthetic profile']));
        } else {
            $profiles->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb('get', 'userProfile/edit/100', [], [
            UserProfileService::class => $profiles,
        ], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!$allowed) {
            self::assertSame([
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ], $body);

            return;
        }

        $html = $body['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $body);
        $form = (new Crawler($html))->filterXPath(
            '//form[@id="frmProfile" and @method="post" and @data-onsubmit="appMgmt/save"'
            . ' and @data-action-route="userProfile/saveEdit/100"]'
        );
        self::assertCount(1, $form);
        $name = $form->filterXPath(
            './/input[@name="profile_name" and @type="text" and @required and not(@disabled or @readonly)]'
        );
        self::assertCount(1, $name);
        self::assertSame('Synthetic profile', $name->attr('value'));
    }

    #[Test]
    public function userProfileSearchRejectsProfileWithoutProfileManagement(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmUsers(true)->setMgmProfiles(false);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'userProfile/search',
            overrides: [UserProfileService::class => $profiles],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame([
            'status' => 'ERROR',
            'description' => "You don't have permission to do this operation",
            'data' => null,
        ], json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function userProfileSearchRendersTheReturnedProfileForManageProfilesGrant(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmProfiles(true);
        $profile = new UserProfile(['id' => 42, 'name' => 'Synthetic Profile']);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->expects(self::once())
            ->method('search')
            ->with(new ItemSearchDto('synthetic', 2, 2))
            ->willReturn(QueryResult::withTotalNumRows([$profile], 3));

        $result = $this->dispatchWeb(
            'get',
            'userProfile/search',
            overrides: [UserProfileService::class => $profiles],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'synthetic', 'start' => '2', 'count' => '2']
        );

        self::assertSame(200, $result['code']);
        $json = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);
        $grid = new Crawler($html);
        $rowPath = '//tbody[@id="data-rows-tblProfiles"]/tr[@data-item-id]';
        $rows = $grid->filterXPath($rowPath);
        self::assertCount(1, $rows);
        self::assertSame('42', $rows->attr('data-item-id'));
        self::assertSame('Synthetic Profile', $grid->filterXPath($rowPath . '/td[@class="cell-data"]')->text());
    }

    /**
     * @param array<string, mixed> $post
     * @param array<class-string, mixed> $overrides
     * @param array<string, string> $server
     * @param array<string, string> $query
     * @return array{body: string, code: int}
     */
    private function dispatchWeb(
        string $method,
        string $route,
        array $post = [],
        array $overrides = [],
        array $server = [],
        ?string $sessionCsrf = null,
        array $query = []
    ): array {
        $request = IntegrationTestCase::buildRequest($method, 'index.php', ['r' => $route] + $query, $post, [], $server);

        $user = $this->sessionUser ?? $this->makeUserDto(1, false);
        $profile = $this->sessionProfile ?? new ProfileData();
        $loggedIn = $this->sessionLoggedIn;
        $authCompleted = $this->sessionAuthCompleted;
        $lastActivity = $this->sessionLastActivity;
        $sessionTimeout = $this->sessionTimeout;

        $sessionStub = $this->createStub(SessionContext::class);
        $sessionStub->method('isLoggedIn')->willReturnCallback(static function () use (&$loggedIn): bool {
            return $loggedIn;
        });
        $sessionStub->method('getAuthCompleted')->willReturnCallback(static function () use (&$authCompleted): bool {
            return $authCompleted;
        });
        $sessionStub->method('getUserData')->willReturn($user);
        $sessionStub->method('getUserProfile')->willReturn($profile);
        $sessionStub->method('getLocale')->willReturn('en_US');
        $sessionStub->method('getCSRF')->willReturn($sessionCsrf);
        $sessionStub->method('getLastActivity')->willReturnCallback(static function () use (&$lastActivity): int {
            return $lastActivity;
        });
        $sessionStub->method('getSessionTimeout')->willReturn($sessionTimeout);
        $sessionStub->method('restart')->willReturnCallback(
            static function () use (&$loggedIn, &$authCompleted, &$lastActivity): void {
                $loggedIn = false;
                $authCompleted = false;
                $lastActivity = 0;
            }
        );

        $baseOverrides = [
            Context::class => $sessionStub,
            SessionContext::class => $sessionStub,
            AclInterface::class => factory(
                static fn(ContainerInterface $c): Acl => new Acl(
                    $c->get(Context::class),
                    $c->get(EventDispatcherInterface::class),
                    $c->get(ActionsInterface::class)
                )
            ),
            'paths' => decorate(static function (array $paths): array {
                $paths[] = [
                    Path::VIEW,
                    FileSystem::buildPath(REAL_APP_ROOT, 'app', 'modules', 'web', 'themes'),
                ];

                return $paths;
            }),
        ];

        $container = $this->buildContainer($request, array_merge($baseOverrides, $overrides));

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
            $output = (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        /** @var Response $response */
        $response = $container->get(Response::class);

        return [
            'body' => (string)$response->body() ?: $output,
            'code' => $response->status()->getCode(),
        ];
    }

    #[Test]
    #[DataProvider('accessManagerTabCases')]
    public function accessManagerIndexLoadsOnlyGrantedTabs(
        array $grants,
        bool $publicLinksEnabled,
        ?string $expectedGrid
    ): void {
        $this->sessionProfile = new ProfileData($grants);
        $this->configOverrides['isPublinksEnabled'] = $publicLinksEnabled;

        $overrides = [];
        foreach ([
            'tblUsers' => UserService::class,
            'tblGroups' => UserGroupService::class,
            'tblProfiles' => UserProfileService::class,
            'tblTokens' => AuthTokenService::class,
            'tblLinks' => PublicLinkService::class,
        ] as $grid => $serviceClass) {
            $service = $this->createMock($serviceClass);
            if ($grid === $expectedGrid) {
                $service->expects(self::once())
                    ->method('search')
                    ->with(new ItemSearchDto(null, 0, 10))
                    ->willReturn(QueryResult::withTotalNumRows([]));
            } else {
                $service->expects(self::never())->method('search');
            }
            $overrides[$serviceClass] = $service;
        }

        $result = $this->dispatchWeb(
            'get',
            'accessManager/index',
            overrides: $overrides,
            server: [
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => self::USER_WRITE_CSRF,
            ],
            sessionCsrf: self::USER_WRITE_CSRF
        );

        self::assertSame(200, $result['code']);
        $html = new Crawler($result['body']);
        $grids = $html->filterXPath(
            '//div[@role="tabpanel" and @data-tab-route="accessManager/index"]//div[starts-with(@id, "data-table-")]'
        )->extract(['id']);
        self::assertSame($expectedGrid === null ? [] : ['data-table-' . $expectedGrid], $grids);
        if ($expectedGrid === null) {
            self::assertStringContainsString('No sections available', $html->text());
        }
    }

    public static function accessManagerTabCases(): array
    {
        return [
            'no grants' => [[], true, null],
            'users' => [['mgmUsers' => true], true, 'tblUsers'],
            'groups' => [['mgmGroups' => true], true, 'tblGroups'],
            'profiles' => [['mgmProfiles' => true], true, 'tblProfiles'],
            'API tokens' => [['mgmApiTokens' => true], true, 'tblTokens'],
            'public links enabled' => [['mgmPublicLinks' => true], true, 'tblLinks'],
            'public links disabled' => [['mgmPublicLinks' => true], false, null],
        ];
    }
}
