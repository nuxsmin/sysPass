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

namespace SP\Tests\Modules\Web\Controllers\Account;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SessionHandlerInterface;
use SP\Core\Acl\Acl;
use SP\Core\Context\Session;
use SP\Core\Context\SessionLifecycleHandler;
use SP\Core\Crypt\Csrf;
use SP\Core\Crypt\Session as CryptSession;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\LoginMasterPassService;
use SP\Domain\Auth\Providers\AuthProviderService;
use SP\Domain\Auth\Providers\AuthResult;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Auth\Providers\Database\DatabaseAuthData;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Crypt\Vault;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\InjectCrypt;
use SP\Tests\InjectVault;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for the account area.
 */
#[Group('integration')]
#[InjectVault]
final class AccountDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_PAGE = 'You don\'t have permission to access this page';
    private const DENIED_OP = 'You don\'t have permission to do this operation';

    private function accountStateDigest(): string
    {
        $pdo = getDbHandler()->getConnection();
        $state = [];
        foreach (['Account', 'AccountHistory', 'CustomFieldData', 'AccountToUser', 'AccountToUserGroup', 'AccountToTag', 'AccountToFavorite', 'AccountFile', 'PublicLink'] as $table) {
            $rows = $pdo->query('SELECT * FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC);
            $serialized = array_map('serialize', $rows);
            sort($serialized);
            $state[$table] = $serialized;
        }

        return hash('sha256', serialize($state));
    }

    #[Test]
    public function favoriteMarkAndUnmarkPreserveStateForAnonymousRequests(): void
    {
        $pdo = getDbHandler()->getConnection();
        $rows = static fn() => $pdo->query('SELECT accountId, userId FROM AccountToFavorite ORDER BY accountId, userId')->fetchAll(\PDO::FETCH_ASSOC);
        $pdo->exec('DELETE FROM AccountToFavorite WHERE accountId = 1 AND userId = 1');
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('isLoggedIn')->willReturn(false);
        $anonymous->method('getAuthCompleted')->willReturn(false);
        $anonymous->method('getUserData')->willReturn(new UserDto());

        $before = $rows();
        $deniedMark = $this->dispatch('post', 'accountFavorite/mark/1', [], [], [Context::class => $anonymous]);
        self::assertTrue($deniedMark['body'] === '', 'Anonymous mark must not return a response body');
        self::assertSame($before, $rows());

        $mark = $this->dispatch('post', 'accountFavorite/mark/1');
        $this->assertJsonOk($mark, 'Favorite added');
        $marked = $rows();
        self::assertCount(count($before) + 1, $marked);
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM AccountToFavorite WHERE accountId = 1 AND userId = 1')->fetchColumn());
        $otherRows = array_values(array_filter($marked, static fn(array $row): bool => (int)$row['accountId'] !== 1 || (int)$row['userId'] !== 1));
        self::assertSame($before, $otherRows);

        $deniedUnmark = $this->dispatch('post', 'accountFavorite/unmark/1', [], [], [Context::class => $anonymous]);
        self::assertTrue($deniedUnmark['body'] === '', 'Anonymous unmark must not return a response body');
        self::assertSame($marked, $rows());
        $unmark = $this->dispatch('post', 'accountFavorite/unmark/1');
        $this->assertJsonOk($unmark, 'Favorite deleted');
        self::assertSame($before, $rows());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function viewRendersFixtureAccountAndCustomFields(): void
    {
        $countView = (int)$this->fetchValue('SELECT countView FROM Account WHERE id = 1');

        $result = $this->dispatch('get', 'account/view/1');

        self::assertSame(200, $result['code']);
        self::assertStringContainsString('Google', $result['body']);
        self::assertStringContainsString('google.com', $result['body']);
        self::assertStringContainsString('Prueba', $result['body']);
        self::assertStringContainsString('some_data', $result['body']);
        self::assertSame($countView + 1, (int)$this->fetchValue('SELECT countView FROM Account WHERE id = 1'));
    }

    #[Test]
    #[InjectCrypt]
    #[RunInSeparateProcess]
    public function directLinkOpensTheAccount(): void
    {
        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);
        $acl->method('getRouteFor')->willReturnCallback(
            static fn(int $actionId): string => $actionId === AclActionsInterface::ACCOUNT_VIEW ? 'account/view' : (string)$actionId
        );
        $result = $this->dispatch('get', 'account/view/1', [], [], [AclInterface::class => $acl]);
        $crawler = new \Symfony\Component\DomCrawler\Crawler($result['body']);
        $url = $crawler->filterXPath('//a[@title="Direct Link"]')->attr('href');
        $query = (string)parse_url($url, PHP_URL_QUERY);
        parse_str($query, $params);

        self::assertSame('account/view/1', $params['r'] ?? null);
        self::assertNotEmpty($params['h'] ?? null);

        $anonymous = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
        $anonymous->method('isLoggedIn')->willReturn(false);
        $anonymous->method('getAuthCompleted')->willReturn(false);
        $anonymous->method('getUserData')->willReturn(new UserDto());
        $request = self::buildRequest('get', 'index.php', $params, [], [], ['QUERY_STRING' => $query]);
        $container = $this->buildContainer($request, [\SP\Domain\Core\Context\Context::class => $anonymous]);
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        $response = $container->get(\Klein\Response::class);
        self::assertSame(302, $response->code());
        $headers = $response->headers()->all();
        $location = (string)($headers['location'] ?? $headers['Location'] ?? '');
        $loginQuery = (string)parse_url($location, PHP_URL_QUERY);
        parse_str($loginQuery, $loginParams);
        self::assertSame('login', $loginParams['r'] ?? null);
        self::assertSame('account/view/1', $loginParams['from'] ?? null);
        self::assertNotEmpty($loginParams['h'] ?? null);

        $request = self::buildRequest('get', 'index.php', $loginParams, [], [], ['QUERY_STRING' => $loginQuery]);
        $container = $this->buildContainer($request, [\SP\Domain\Core\Context\Context::class => $anonymous]);
        ob_start();
        try {
            self::runApp($container);
        } finally {
            $loginBody = (string)ob_get_clean();
        }
        $response = $container->get(\Klein\Response::class);
        $loginBody = (string)$response->body() ?: $loginBody;
        $loginForm = new \Symfony\Component\DomCrawler\Crawler($loginBody);
        $from = $loginForm->filterXPath('//input[@name="from"]')->attr('value');
        $signature = $loginForm->filterXPath('//input[@name="h"]')->attr('value');
        self::assertSame('account/view/1', $from);
        self::assertNotEmpty($signature);

        $auth = $this->createStub(AuthProviderService::class);
        $auth->method('doAuth')->willReturnCallback(function (UserLoginDto $login, callable $callback): UserDto {
            $user = $this->getUserDataDto();
            $callback(new AuthResult(AuthType::Database, (new DatabaseAuthData(true, $user))->success()));

            return $user;
        });
        $loginUser = $this->createStub(\SP\Domain\Auth\Ports\LoginUserService::class);
        $loginUser->method('checkUser')->willReturn(
            new \SP\Domain\Auth\Dtos\LoginResponseDto(\SP\Domain\Auth\Services\LoginStatus::PASS, '')
        );
        $tracking = $this->createStub(\SP\Domain\Security\Ports\TrackService::class);
        $tracking->method('buildTrackRequest')->willReturnCallback(
            static fn(string $source) => new \SP\Domain\Security\Dtos\TrackRequest(time(), $source, '127.0.0.1')
        );
        $session = new Session();
        $sessionDefinitions = [Context::class => $session, SessionHandlerInterface::class => null];
        $keyLoader = self::createStub(LoginMasterPassService::class);
        $keyLoader->method('loadMasterPass')->willReturnCallback(static function () use ($session): void {
            CryptSession::saveSessionKey('synthetic master key', $session);
        });

        try {
            $loginResult = $this->dispatch('post', 'login/login', [], [
                'user' => 'synthetic-user', 'pass' => 'synthetic-password', 'from' => $from, 'h' => $signature,
            ], $sessionDefinitions + [
                AuthProviderService::class => $auth,
                \SP\Domain\Auth\Ports\LoginUserService::class => $loginUser,
                LoginMasterPassService::class => $keyLoader,
                \SP\Domain\Security\Ports\TrackService::class => $tracking,
            ]);
            $loginJson = json_decode($loginResult['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('OK', $loginJson['status'], (string)($loginJson['description'] ?? ''));
            self::assertTrue($session->getAuthCompleted());
            parse_str((string)parse_url($loginJson['data']['url'], PHP_URL_QUERY), $returnParams);
            self::assertSame('account/view/1', $returnParams['r'] ?? null);
            Session::close();
            $linkedAccount = $this->dispatch('get', $returnParams['r'], definitionsOverride: [
                Context::class => new Session(),
                SessionHandlerInterface::class => null,
            ]);
            self::assertStringContainsString('Google', $linkedAccount['body']);
        } finally {
            if ($session->isInitialized() && session_id() !== '') {
                SessionLifecycleHandler::clean();
            }
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function editRendersFixtureAccountForm(): void
    {
        $result = $this->dispatch('get', 'account/edit/1');

        $this->assertResponseWasDispatched($result);
        self::assertStringContainsString('Google', $result['body']);
        self::assertStringContainsString('account/saveEdit', $result['body']);
        self::assertStringContainsString('Prueba', $result['body']);
    }

    #[Test]
    #[InjectCrypt]
    public function createFiltersClientsWithoutClientManagementAccess(): void
    {
        $user = UserDto::fromModel(UserDataGenerator::factory()->buildUserData())
            ->mutate([
                'id' => 999,
                'userGroupId' => 5,
                'userProfileId' => 3,
                'login' => 'no_client_mgr',
                'name' => 'No Client Manager',
                'lastUpdateMPass' => 1528236611,
                'isAdminApp' => false,
                'isAdminAcc' => false,
                'preferences' => new UserPreferences(['lang' => 'en_US']),
            ]);
        $profile = (new ProfileData())->setAccAdd(true)->setMgmCustomers(false);

        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($user);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getCSRF')->willReturn(null);

        $result = $this->dispatch('get', 'account/create', [], [], [
            Context::class => $context,
            SessionContext::class => $context,
            AclInterface::class => $this->denyAclFor(AclActionsInterface::CLIENT),
        ]);

        $this->assertResponseWasDispatched($result);
        self::assertSame(1, preg_match('/<select\b[^>]*id="client_id"[^>]*>([\s\S]*?)<\/select>/', $result['body'], $matches));
        self::assertStringContainsString('Microsoft', $matches[1]);
        self::assertStringContainsString('Amazon', $matches[1]);
        self::assertStringNotContainsString('Google', $matches[1]);
        self::assertStringNotContainsString('Apple', $matches[1]);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveEditPersistsAccountChanges(): void
    {
        $result = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Google DB',
                'login' => 'db-login',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '1',
                'url' => 'https://db.example.com',
                'notes' => 'Updated notes',
                'tags_update' => '1',
                'tags' => ['1', '2', '3'],
            ]
        );

        $json = $this->assertJsonOk($result, 'Account updated');
        self::assertSame(1, $json['data']['itemId'] ?? null);

        self::assertSame('Google DB', $this->fetchValue('SELECT name FROM Account WHERE id = 1'));
        self::assertSame('db-login', $this->fetchValue('SELECT login FROM Account WHERE id = 1'));
        self::assertSame('https://db.example.com', $this->fetchValue('SELECT url FROM Account WHERE id = 1'));
        self::assertSame('Updated notes', $this->fetchValue('SELECT notes FROM Account WHERE id = 1'));
        self::assertSame(
            1,
            (int)$this->fetchValue(
                'SELECT COUNT(*) FROM AccountToTag WHERE accountId = 1 AND tagId = 3'
            )
        );
    }

    /**
     * An admin may leave the Owner/Main Group selects on their empty default.
     * Creation must then fall back to the current user and group.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCreateDefaultsOwnerAndGroupToCurrentUserWhenNotSelected(): void
    {
        $result = $this->dispatch(
            'post',
            'account/saveCreate',
            [],
            [
                'name' => 'Account Without Owner',
                'login' => 'no-owner',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'secret',
                'password_repeat' => 'secret',
                'owner_id' => '',
                'main_usergroup_id' => '',
            ],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))]
        );

        self::assertSame(200, $result['code']);
        $json = $this->assertJsonOk($result, 'Account created');
        self::assertSame(['status', 'description', 'data'], array_keys($json));
        self::assertSame(['itemId', 'nextAction'], array_keys($json['data']));
        self::assertSame('account/edit', $json['data']['nextAction']);
        $itemId = $json['data']['itemId'];
        self::assertIsInt($itemId);
        self::assertGreaterThan(0, $itemId);
        self::assertSame(1, (int)$this->fetchValue('SELECT userId FROM Account WHERE id = ' . $itemId));
        self::assertSame(1, (int)$this->fetchValue('SELECT userGroupId FROM Account WHERE id = ' . $itemId));
    }

    #[Test]
    #[InjectCrypt]
    public function saveCreateRejectsMissingOrInvalidCsrfWithoutCreatingAccount(): void
    {
        $token = 'v2.synthetic-create-token';
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
            'getCSRF' => $token,
        ]);
        $definitions = [
            Context::class => $context,
            CsrfHandler::class => autowire(Csrf::class),
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
        ];
        $fields = [
            'name' => 'Synthetic CSRF Create',
            'login' => 'synthetic-csrf-create',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
        ];
        $headers = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $route = 'account/saveCreate';
        $before = $this->accountStateDigest();

        foreach ([
            'missing header' => [],
            'mismatched token' => ['HTTP_X_CSRF' => 'v2.synthetic-other-token'],
        ] as $case => $csrfHeader) {
            $result = $this->dispatch('post', $route, [], $fields, $definitions, $headers + $csrfHeader);

            self::assertSame(500, $result['code'], $case);
            self::assertSame(
                ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null],
                $this->decodeJson($result['body']),
                $case
            );
            self::assertSame($before, $this->accountStateDigest(), $case);
        }

        $allowed = $this->dispatch('post', $route, [], $fields, $definitions, $headers + ['HTTP_X_CSRF' => $token]);
        self::assertSame(200, $allowed['code']);
        $json = $this->assertJsonOk($allowed, 'Account created');
        $id = $json['data']['itemId'];
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
        self::assertSame($fields['login'], $this->fetchValue('SELECT login FROM Account WHERE id = ' . $id));
    }

    #[Test]
    #[InjectCrypt]
    public function saveCreatePersistsAccountAndAuditEvent(): void
    {
        $pdo = getDbHandler()->getConnection();
        $audit = static fn() => $pdo->query("SELECT id, userId, login, level, description FROM EventLog WHERE action = 'create.account' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $before = $audit();
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge($this->getConfigData(), ['isLogEnabled' => true, 'getLogEvents' => ['create.account']])
        );
        $configFileService = self::createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        $countBefore = (int)$this->fetchValue('SELECT COUNT(*) FROM Account');
        $stateBefore = $this->accountStateDigest();
        $denied = $this->dispatch('post', 'account/saveCreate', [], [
            'name' => 'Synthetic Denied Create Audit',
            'login' => 'synthetic-denied-create-audit',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
        ], [
            ConfigDataInterface::class => $configData,
            ConfigFileService::class => $configFileService,
            AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_CREATE),
        ]);
        $this->assertJsonDenied($denied, self::DENIED_OP);
        self::assertSame($countBefore, (int)$this->fetchValue('SELECT COUNT(*) FROM Account'));
        self::assertTrue(hash_equals($stateBefore, $this->accountStateDigest()), 'Denied create must preserve account-related state');
        self::assertTrue($before === $audit(), 'Denied create must preserve audit rows');

        $result = $this->dispatch('post', 'account/saveCreate', [], [
            'name' => 'Synthetic Create Audit',
            'login' => 'synthetic-create-audit',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
            'owner_id' => '1',
            'main_usergroup_id' => '1',
        ], [ConfigDataInterface::class => $configData, ConfigFileService::class => $configFileService]);

        $json = $this->assertJsonOk($result, 'Account created');
        $id = (int)($json['data']['itemId'] ?? 0);
        self::assertGreaterThan(0, $id);
        $account = $pdo->prepare('SELECT name, login FROM Account WHERE id = ?');
        $account->execute([$id]);
        self::assertSame(['name' => 'Synthetic Create Audit', 'login' => 'synthetic-create-audit'], $account->fetch(\PDO::FETCH_ASSOC));
        $after = $audit();
        self::assertCount(count($before) + 1, $after);
        self::assertTrue($before === array_slice($after, 0, count($before)), 'Existing create audit rows must be unchanged');
        $event = $after[count($before)];
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue(implode(PHP_EOL, ['Account created', 'Account: Synthetic Create Audit', 'Client: Google']) === $event['description'], 'Create audit must identify the account and client');
    }

    #[Test]
    #[InjectCrypt]
    public function saveCopyPersistsAccountAndAuditEvent(): void
    {
        $pdo = getDbHandler()->getConnection();
        $audit = static fn() => $pdo->query("SELECT id, userId, login, level, description FROM EventLog WHERE action = 'create.account' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $before = $audit();
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge($this->getConfigData(), ['isLogEnabled' => true, 'getLogEvents' => ['create.account']])
        );
        $configFileService = self::createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        $countBefore = (int)$this->fetchValue('SELECT COUNT(*) FROM Account');
        $stateBefore = $this->accountStateDigest();
        $denied = $this->dispatch('post', 'account/saveCopy', [], [
            'name' => 'Synthetic Denied Copy Audit',
            'login' => 'synthetic-denied-copy-audit',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
        ], [
            ConfigDataInterface::class => $configData,
            ConfigFileService::class => $configFileService,
            AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_CREATE),
        ]);
        $this->assertJsonDenied($denied, self::DENIED_OP);
        self::assertSame($countBefore, (int)$this->fetchValue('SELECT COUNT(*) FROM Account'));
        self::assertTrue(hash_equals($stateBefore, $this->accountStateDigest()), 'Denied copy must preserve account-related state');
        self::assertTrue($before === $audit(), 'Denied copy must preserve audit rows');

        $result = $this->dispatch('post', 'account/saveCopy', [], [
            'name' => 'Synthetic Copy Audit',
            'login' => 'synthetic-copy-audit',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
            'owner_id' => '1',
            'main_usergroup_id' => '1',
        ], [
            ConfigDataInterface::class => $configData,
            ConfigFileService::class => $configFileService,
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
        ]);

        self::assertSame(200, $result['code']);
        $json = $this->assertJsonOk($result, 'Account created');
        self::assertSame(['status', 'description', 'data'], array_keys($json));
        self::assertSame(['itemId', 'nextAction'], array_keys($json['data']));
        self::assertSame('account/edit', $json['data']['nextAction']);
        $id = $json['data']['itemId'];
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
        $account = $pdo->prepare('SELECT name, login FROM Account WHERE id = ?');
        $account->execute([$id]);
        self::assertSame(['name' => 'Synthetic Copy Audit', 'login' => 'synthetic-copy-audit'], $account->fetch(\PDO::FETCH_ASSOC));
        $after = $audit();
        self::assertCount(count($before) + 1, $after);
        self::assertTrue($before === array_slice($after, 0, count($before)), 'Existing copy audit rows must be unchanged');
        $event = $after[count($before)];
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue(implode(PHP_EOL, ['Account created', 'Account: Synthetic Copy Audit', 'Client: Google']) === $event['description'], 'Copy audit must identify the account and client');
    }


    /**
     * A freshly created account has no edit date or URL. Searching for it must
     * not pass those null values to string-only helpers.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function searchAfterCreateHandlesAccountWithoutDateEdit(): void
    {
        $name = 'Account Without Edit Date';

        $create = $this->dispatch(
            'post',
            'account/saveCreate',
            [],
            [
                'name' => $name,
                'login' => 'no-date-edit',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'secret',
                'password_repeat' => 'secret',
                'owner_id' => '',
                'main_usergroup_id' => '',
            ]
        );

        $json = $this->assertJsonOk($create, 'Account created');
        $itemId = (int)($json['data']['itemId'] ?? 0);

        self::assertGreaterThan(0, $itemId);
        self::assertNull($this->fetchValue('SELECT dateEdit FROM Account WHERE id = ' . $itemId));
        self::assertNull($this->fetchValue('SELECT url FROM Account WHERE id = ' . $itemId));

        $edit = $this->dispatch('get', 'account/edit/' . $itemId);

        $this->assertResponseWasDispatched($edit);
        self::assertStringNotContainsString('must be of type', $edit['body']);
        self::assertStringContainsString($name, $edit['body']);

        $accountAcl = self::createStub(AccountAclService::class);
        $accountAcl->method('getForSearch')->willReturn([
            $itemId => (new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH))
                ->setResultView(true)
                ->setShowView(true),
        ]);

        $result = $this->dispatch(
            'post',
            'account/search',
            [],
            [
                'search' => $name,
                'isAjax' => '1',
                'start' => '0',
                'skey' => '0',
                'sorder' => '0',
                'searchfav' => '',
            ],
            [AccountAclService::class => $accountAcl]
        );

        $this->assertResponseWasDispatched($result);
        self::assertStringNotContainsString('must be of type', $result['body']);
        self::assertStringContainsString($name, $result['body']);
        self::assertStringContainsString('btn-favorite-' . $itemId, $result['body']);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveEditPassPersistsPasswordAndRunsEventClosure(): void
    {
        $passDate = (int)$this->fetchValue('SELECT passDate FROM Account WHERE id = 1');
        $previousPass = $this->fetchValue('SELECT pass FROM Account WHERE id = 1');

        $result = $this->dispatch(
            'post',
            'account/saveEditPass/1',
            [],
            [
                'password' => 'new-password',
                'password_repeat' => 'new-password',
                'owner_id' => '1',
            ],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))]
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Password updated', 'data' => ['itemId' => 1, 'nextAction' => 'account/view']],
            $this->decodeJson($result['body'])
        );

        $storedPass = $this->fetchValue('SELECT pass FROM Account WHERE id = 1');
        self::assertTrue($storedPass === 'some_data' && $storedPass !== $previousPass, 'The fixture ciphertext must replace the stored credential');
        self::assertSame(1, (int)$this->fetchValue('SELECT userEditId FROM Account WHERE id = 1'));
        self::assertGreaterThan(
            $passDate,
            (int)$this->fetchValue('SELECT passDate FROM Account WHERE id = 1')
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewIsDeniedWith403AndDoesNotMutateData(): void
    {
        $countView = (int)$this->fetchValue('SELECT countView FROM Account WHERE id = 1');

        $result = $this->dispatch(
            'get',
            'account/view/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_VIEW)]
        );

        self::assertSame(403, $result['code'], $result['body']);
        self::assertStringContainsString(self::DENIED_PAGE, $result['body']);

        self::assertSame(
            $countView,
            (int)$this->fetchValue('SELECT countView FROM Account WHERE id = 1')
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editIsDeniedWith403AndDoesNotMutateData(): void
    {
        $name = $this->fetchValue('SELECT name FROM Account WHERE id = 1');
        $pass = $this->fetchValue('SELECT pass FROM Account WHERE id = 1');

        $result = $this->dispatch(
            'get',
            'account/edit/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_EDIT)]
        );

        self::assertSame(403, $result['code'], $result['body']);
        self::assertStringContainsString(self::DENIED_PAGE, $result['body']);

        self::assertSame($name, $this->fetchValue('SELECT name FROM Account WHERE id = 1'));
        self::assertSame($pass, $this->fetchValue('SELECT pass FROM Account WHERE id = 1'));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveEditIsDeniedWithoutAccountEditAccessAndDoesNotMutateData(): void
    {
        $result = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Hacked',
                'login' => 'hacked',
                'client_id' => '1',
                'category_id' => '1',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_OP);

        self::assertSame('Google', $this->fetchValue('SELECT name FROM Account WHERE id = 1'));
        self::assertSame('admin', $this->fetchValue('SELECT login FROM Account WHERE id = 1'));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCreateIsDeniedWithoutAccountCreateAccessAndDoesNotCreateAccount(): void
    {
        $result = $this->dispatch(
            'post',
            'account/saveCreate',
            [],
            [
                'name' => 'Denied Create Attempt',
                'login' => 'denied-create',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'secret',
                'password_repeat' => 'secret',
                'owner_id' => '',
                'main_usergroup_id' => '',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_CREATE)]
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => self::DENIED_OP, 'data' => null],
            $this->decodeJson($result['body'])
        );

        self::assertSame(
            0,
            (int)$this->fetchValue("SELECT COUNT(*) FROM Account WHERE name = 'Denied Create Attempt'")
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCopyIsDeniedWithoutAccountCreateAccessAndDoesNotCreateAccount(): void
    {
        $result = $this->dispatch(
            'post',
            'account/saveCopy',
            [],
            [
                'name' => 'Denied Copy Attempt',
                'login' => 'denied-copy',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'secret',
                'password_repeat' => 'secret',
                'owner_id' => '',
                'main_usergroup_id' => '',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ACCOUNT_CREATE)]
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => self::DENIED_OP, 'data' => null],
            $this->decodeJson($result['body'])
        );

        self::assertSame(
            0,
            (int)$this->fetchValue("SELECT COUNT(*) FROM Account WHERE name = 'Denied Copy Attempt'")
        );
    }

    #[Test]
    #[InjectCrypt]
    public function saveCopyRejectsInvalidFieldsWithoutCreatingAccount(): void
    {
        $validFields = [
            'name' => 'Synthetic Rejected Copy',
            'login' => 'synthetic-rejected-copy',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'synthetic-only',
            'password_repeat' => 'synthetic-only',
        ];
        $before = $this->accountStateDigest();

        foreach ([
            'whitespace name' => ['An account name needed', ['name' => '   ']],
            'mismatched passwords' => ['Passwords do not match', ['password_repeat' => 'synthetic-mismatch']],
        ] as $case => [$description, $invalidFields]) {
            $response = $this->dispatch('post', 'account/saveCopy', [], $invalidFields + $validFields);

            self::assertSame(400, $response['code'], $case);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($response['body']),
                $case
            );
            self::assertSame($before, $this->accountStateDigest(), $case);
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveEditPassIsDeniedWithoutAccountEditPassAccessAndDoesNotMutateData(): void
    {
        $pass = $this->fetchValue('SELECT pass FROM Account WHERE id = 1');
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminApp' => false, 'isAdminAcc' => false]),
            'getUserProfile' => (new ProfileData())->setAccEdit(true),
        ]);

        $result = $this->dispatch(
            'post',
            'account/saveEditPass/1',
            [],
            [
                'password' => 'hacked-password',
                'password_repeat' => 'hacked-password',
            ],
            [
                Context::class => $context,
                AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            ]
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => self::DENIED_OP, 'data' => null],
            $this->decodeJson($result['body'])
        );

        self::assertSame($pass, $this->fetchValue('SELECT pass FROM Account WHERE id = 1'));
    }

    #[Test]
    public function saveEditPassRejectsMismatchedPasswordsWithoutMutatingAccountState(): void
    {
        $before = $this->accountStateDigest();
        $result = $this->dispatch(
            'post',
            'account/saveEditPass/1',
            [],
            ['password' => 'SyntheticNewAccountPass1!', 'password_repeat' => 'SyntheticOtherAccountPass2!'],
            [AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class))]
        );

        self::assertSame(400, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Passwords do not match', 'data' => null],
            $this->decodeJson($result['body'])
        );
        self::assertSame($before, $this->accountStateDigest());
    }

    #[Test]
    public function saveEditPassRejectsMissingSessionAuthorizationOrRequestToken(): void
    {
        $token = 'v2.synthetic-account-password-token';
        $sessionError = [
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ];
        $tokenError = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];
        $before = $this->accountStateDigest();

        foreach ([
            'anonymous' => [false, false, $token, 200, $sessionError],
            'incomplete' => [true, false, $token, 200, $sessionError],
            'missing token' => [true, true, '', 500, $tokenError],
            'invalid token' => [true, true, 'v2.synthetic-other-token', 500, $tokenError],
        ] as $case => [$loggedIn, $authCompleted, $requestToken, $code, $expected]) {
            $context = self::createConfiguredStub(SessionContext::class, [
                'isLoggedIn' => $loggedIn,
                'getAuthCompleted' => $authCompleted,
                'getUserData' => $this->getUserDataDto(),
                'getUserProfile' => $this->getUserProfile(),
                'getCSRF' => $token,
            ]);
            $result = $this->dispatch(
                'post',
                'account/saveEditPass/1',
                [],
                ['password' => 'SyntheticAccountPass3!', 'password_repeat' => 'SyntheticAccountPass3!'],
                [Context::class => $context],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $requestToken]
            );

            self::assertSame($code, $result['code'], $case);
            self::assertSame($expected, $this->decodeJson($result['body']), $case);
            self::assertSame($before, $this->accountStateDigest(), $case);
        }
    }

    #[Test]
    #[InjectCrypt]
    public function saveCreateRejectsInvalidFieldsAndIncompatiblePrivacyAndRollsBackCustomFields(): void
    {
        $initialCount = (int)$this->fetchValue('SELECT COUNT(*) FROM Account');

        $validFields = [
            'name' => 'Valid Account',
            'login' => 'valid-login',
            'client_id' => '1',
            'category_id' => '1',
            'password' => 'secret',
            'password_repeat' => 'secret',
        ];
        $invalidCases = [
            'whitespace name' => ['An account name needed', ['name' => '   ']],
            'oversized name' => ['An account name needed', ['name' => str_repeat('N', 101)]],
            'oversized login' => ['Invalid login', ['login' => str_repeat('L', 51)]],
            'oversized url' => ['Invalid URL', ['url' => 'https://example.test/' . str_repeat('u', 240)]],
            'nonexistent client' => ['A client is needed', ['client_id' => '99999']],
            'nonexistent category' => ['A category is needed', ['category_id' => '99999']],
            'incompatible privacy' => ['Invalid privacy configuration', [
                'owner_id' => '1',
                'main_usergroup_id' => '2',
                'private_enabled' => 'on',
                'private_group_enabled' => 'on',
            ]],
        ];

        foreach ($invalidCases as $label => [$description, $invalidFields]) {
            $res = $this->dispatch('post', 'account/saveCreate', [], $invalidFields + $validFields);
            self::assertSame(400, $res['code'], $label . ': ' . $res['body']);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($res['body']),
                $label
            );
        }

        // Atomic rollback when a custom field definition does not exist
        $cfFailRes = $this->dispatch(
            'post',
            'account/saveCreate',
            [],
            [
                'name' => 'Atomic Rollback Account',
                'login' => 'atomic-rollback',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'secret',
                'password_repeat' => 'secret',
                'customfield' => [99999 => 'boom'],
            ]
        );
        $cfFailJson = $this->decodeJson($cfFailRes['body']);
        self::assertSame('ERROR', $cfFailJson['status'] ?? null, $cfFailRes['body']);

        // Unprivileged user without accPrivate/accPrivateGroup cannot create with private flags
        $pdo = getDbHandler()->getConnection();
        $limitedProfile = (new ProfileData())
            ->setAccAdd(true)
            ->setAccView(true)
            ->setAccEdit(true)
            ->setAccPrivate(false)
            ->setAccPrivateGroup(false);

        $limitedProfileStmt = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (:name, :profile)');
        $limitedProfileStmt->execute([
            'name' => 'Limited Priv Profile',
            'profile' => Serde::serialize($limitedProfile),
        ]);
        $limitedProfileId = (int)$pdo->lastInsertId();

        $userStmt = $pdo->prepare(
            'INSERT INTO User (name, userGroupId, login, pass, email, userProfileId, isAdminApp, isAdminAcc, isDisabled, hashSalt, isChangePass, isChangedPass, isLdap, isMigrate)
             VALUES (:name, 5, :login, :pass, :email, :profileId, 0, 0, 0, :salt, 0, 0, 0, 0)'
        );
        $userStmt->execute([
            'name' => 'No Priv User',
            'login' => 'no_priv_creator',
            'pass' => 'x',
            'email' => 'no_priv_creator@example.test',
            'profileId' => $limitedProfileId,
            'salt' => sha1('no_priv_creator'),
        ]);
        $limitedUserId = (int)$pdo->lastInsertId();

        $limitedUserDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData())
            ->mutate([
                'id' => $limitedUserId,
                'userGroupId' => 5,
                'userProfileId' => $limitedProfileId,
                'login' => 'no_priv_creator',
                'name' => 'No Priv User',
                'lastUpdateMPass' => time(),
                'isAdminApp' => false,
                'isAdminAcc' => false,
                'preferences' => new UserPreferences(['lang' => 'en_US']),
            ]);

        $limitedVault = self::createStub(\SP\Domain\Core\Crypt\VaultInterface::class);
        $limitedVault->method('getData')->willReturn('12345678900');
        $limitedContext = self::createStub(SessionContext::class);
        $limitedContext->method('isLoggedIn')->willReturn(true);
        $limitedContext->method('getAuthCompleted')->willReturn(true);
        $limitedContext->method('getUserData')->willReturn($limitedUserDto);
        $limitedContext->method('getUserProfile')->willReturn($limitedProfile);
        $limitedContext->method('getCSRF')->willReturn(null);
        $limitedContext->method('getSidStartTime')->willReturn(time());
        $limitedContext->method('getVault')->willReturn($limitedVault);
        $limitedContext->method('getTrasientKey')->willReturnCallback(
            static fn(string $key, mixed $default = null) => $key === Context::MASTER_PASSWORD_KEY ? '12345678900' : $default
        );

        $privDenyRes = $this->dispatch(
            'post',
            'account/saveCreate',
            [],
            [
                'name' => 'Unauthorized Private Create',
                'login' => 'unauth-priv',
                'client_id' => '3',
                'category_id' => '1',
                'private_enabled' => 'on',
                'password' => 'secret',
                'password_repeat' => 'secret',
            ],
            [
                Context::class => $limitedContext,
                SessionContext::class => $limitedContext,
            ]
        );
        self::assertSame(403, $privDenyRes['code']);
        self::assertSame(
            [
                'status' => 'ERROR',
                'description' => "You don't have permission to access this account",
                'data' => 'Please contact to the administrator',
            ],
            $this->decodeJson($privDenyRes['body'])
        );

        self::assertSame($initialCount, (int)$this->fetchValue('SELECT COUNT(*) FROM Account'));
        self::assertSame(
            0,
            (int)$this->fetchValue('SELECT COUNT(*) FROM CustomFieldData WHERE definitionId = 99999')
        );
    }

    #[Test]
    #[InjectCrypt]
    public function saveEditPreservesOmittedFieldsClearsSingleCustomFieldSkipsNoOpAndSelectivelyRevokesPublicLinks(): void
    {
        $pdo = getDbHandler()->getConnection();

        $pdo->exec(
            "INSERT INTO CustomFieldDefinition (id, name, moduleId, required, help, showInList, typeId, isEncrypted)
             VALUES (10, 'Optional Field', 1, 0, 'help', 0, 1, 0)"
        );
        $pdo->exec(
            "INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data, `key`)
             VALUES (1, 1, 10, 'opt-val', '')"
        );

        $pdo->exec(
            "UPDATE Account SET isPrivate = 1, login = 'orig-login', url = 'https://orig.example.test', notes = 'orig-notes' WHERE id = 1"
        );
        $pdo->exec('DELETE FROM PublicLink WHERE itemId = 1');
        $pdo->exec(
            "INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire)
             VALUES (1, 'hash-account-1', 'data', 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 3600)"
        );

        $initialHistoryCount = (int)$this->fetchValue('SELECT COUNT(*) FROM AccountHistory WHERE accountId = 1');
        $tags = $pdo->prepare('SELECT tagId FROM AccountToTag WHERE accountId = 1 ORDER BY tagId');
        $tags->execute();
        $tagsBefore = $tags->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotEmpty($tagsBefore);
        self::assertSame(1, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = 2'));
        self::assertGreaterThan(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = 2'));
        $pdo->exec(
            "INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire)
             VALUES (3, 'synthetic-unrelated-edit-link', 'data', 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 3600)"
        );
        $unrelatedLinks = $pdo->prepare('SELECT id FROM PublicLink WHERE itemId = 3 ORDER BY id');
        $unrelatedLinks->execute();
        $unrelatedLinksBefore = $unrelatedLinks->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotEmpty($unrelatedLinksBefore);

        // 1. Partial POST omitting url, notes, tags, private_enabled, and customfield[1] preserves them
        //    while clearing only customfield[10] = '' deletes definitionId=10 and keeps definitionId=1
        $partialRes = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Google Partial',
                'login' => 'orig-login',
                'client_id' => '1',
                'category_id' => '1',
                'customfield' => [10 => ''],
            ]
        );
        $this->assertJsonOk($partialRes, 'Account updated');

        self::assertSame('Google Partial', $this->fetchValue('SELECT name FROM Account WHERE id = 1'));
        self::assertSame('https://orig.example.test', $this->fetchValue('SELECT url FROM Account WHERE id = 1'));
        self::assertSame('orig-notes', $this->fetchValue('SELECT notes FROM Account WHERE id = 1'));
        self::assertSame(1, (int)$this->fetchValue('SELECT isPrivate FROM Account WHERE id = 1'));
        $tags->execute();
        self::assertSame($tagsBefore, $tags->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, (int)$this->fetchValue('SELECT COUNT(*) FROM CustomFieldData WHERE itemId = 1 AND moduleId = 1 AND definitionId = 1'));
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM CustomFieldData WHERE itemId = 1 AND moduleId = 1 AND definitionId = 10'));
        // Content edits revoke links for both the edited account and its linked child.
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId IN (1, 2)'));

        // Re-seed PublicLink for no-op and permissions-only checks
        $pdo->exec(
            "INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire)
             VALUES (1, 'hash-account-1-v2', 'data', 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 3600)"
        );
        $retainedLinkId = $pdo->lastInsertId();
        $historyAfterPartial = (int)$this->fetchValue('SELECT COUNT(*) FROM AccountHistory WHERE accountId = 1');
        self::assertSame($initialHistoryCount + 1, $historyAfterPartial);
        self::assertSame('Google', $this->fetchValue('SELECT name FROM AccountHistory WHERE accountId = 1 ORDER BY id DESC LIMIT 1'));

        // 2. Identical no-op saveEdit creates 0 new history rows and keeps PublicLink
        $noopRes = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Google Partial',
                'login' => 'orig-login',
                'client_id' => '1',
                'category_id' => '1',
            ]
        );
        $this->assertJsonOk($noopRes, 'Account updated');
        self::assertSame($historyAfterPartial, (int)$this->fetchValue('SELECT COUNT(*) FROM AccountHistory WHERE accountId = 1'));
        self::assertSame($retainedLinkId, (string)$this->fetchValue('SELECT id FROM PublicLink WHERE itemId = 1'));

        // 3. Privacy/permission-only saveEdit creates history and does NOT revoke PublicLink
        $permOnlyRes = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Google Partial',
                'login' => 'orig-login',
                'client_id' => '1',
                'category_id' => '1',
                'private_enabled' => '0',
                'other_users_view_update' => '1',
                'other_users_view' => ['2'],
            ]
        );
        $this->assertJsonOk($permOnlyRes, 'Account updated');
        self::assertSame(0, (int)$this->fetchValue('SELECT isPrivate FROM Account WHERE id = 1'));
        self::assertSame(
            '0',
            (string)$this->fetchValue('SELECT isEdit FROM AccountToUser WHERE accountId = 1 AND userId = 2')
        );
        self::assertSame($historyAfterPartial + 1, (int)$this->fetchValue('SELECT COUNT(*) FROM AccountHistory WHERE accountId = 1'));
        self::assertSame($retainedLinkId, (string)$this->fetchValue('SELECT id FROM PublicLink WHERE itemId = 1'));

        // 4. Explicit clearing via tags_update=1 + empty tags removes all tags & revokes PublicLink
        $clearTagsRes = $this->dispatch(
            'post',
            'account/saveEdit/1',
            [],
            [
                'name' => 'Google Partial',
                'login' => 'orig-login',
                'client_id' => '1',
                'category_id' => '1',
                'tags_update' => '1',
            ]
        );
        $this->assertJsonOk($clearTagsRes, 'Account updated');
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM AccountToTag WHERE accountId = 1'));
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = 1'));
        $unrelatedLinks->execute();
        self::assertSame($unrelatedLinksBefore, $unrelatedLinks->fetchAll(\PDO::FETCH_COLUMN));

        // 5. saveEditPass revokes PublicLink as a content/secret mutation
        $pdo->exec(
            "INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire)
             VALUES (1, 'hash-account-1-v3', 'data', 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 3600)"
        );
        $passRes = $this->dispatch(
            'post',
            'account/saveEditPass/1',
            [],
            [
                'password' => 'rotated-secret',
                'password_repeat' => 'rotated-secret',
            ]
        );
        $this->assertJsonOk($passRes, 'Password updated');
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = 1'));
    }

    #[Test]
    #[InjectCrypt]
    public function copyFormRendersCreatorDefaultsWithoutSourceHistoryLinksOrPublicLink(): void
    {
        $pdo = getDbHandler()->getConnection();
        $name = 'Synthetic Copy Source';
        $login = 'synthetic-copy-source-login';
        $pdo->prepare('UPDATE Account SET name = ?, login = ?, isPrivate = 1, isPrivateGroup = 0 WHERE id = 1')
            ->execute([$name, $login]);
        $pdo->exec(
            "INSERT INTO Account (userGroupId, userId, userEditId, clientId, name, categoryId, login, url, pass, `key`, notes, dateAdd, parentId)
             VALUES (1, 1, 1, 1, 'Linked Child', 1, 'child', 'https://child.test', 'p', 'k', 'n', NOW(), 1)"
        );
        $pdo->exec('DELETE FROM PublicLink WHERE itemId = 1');
        $pdo->exec(
            "INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire)
             VALUES (1, 'copy-source-publink-hash', 'data', 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 3600)"
        );

        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge($this->getConfigData(), ['isPublinksEnabled' => true])
        );
        $configFileService = self::createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);
        $before = $this->accountStateDigest();

        $result = $this->dispatch(
            'get',
            'account/copy/1',
            ['isAjax' => '1'],
            [],
            [
                ConfigDataInterface::class => $configData,
                ConfigFileService::class => $configFileService,
                AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            ]
        );

        self::assertSame(200, $result['code']);
        $crawler = new \Symfony\Component\DomCrawler\Crawler($result['body']);
        $form = $crawler->filterXPath('//form[@id="frmAccount"]');
        self::assertCount(1, $form);
        self::assertSame('post', $form->attr('method'));
        self::assertSame('account/save', $form->attr('data-onsubmit'));
        self::assertSame('account/saveCopy', $form->attr('data-action-route'));
        self::assertSame('', $form->attr('data-item-id'));
        self::assertSame($name, $form->filterXPath('//input[@name="name"]')->attr('value'));
        self::assertSame($login, $form->filterXPath('//input[@name="login"]')->attr('value'));
        self::assertCount(1, $crawler->filterXPath('//button[@type="submit" and @form="frmAccount"]'));
        self::assertStringNotContainsString('copy-source-publink-hash', $result['body']);
        self::assertStringNotContainsString('account/viewHistory', $result['body']);
        self::assertStringNotContainsString('Linked Child', $result['body']);
        self::assertStringContainsString('<input type="hidden" name="private_enabled" value="0">', $result['body']);
        self::assertSame($before, $this->accountStateDigest());
    }
}
