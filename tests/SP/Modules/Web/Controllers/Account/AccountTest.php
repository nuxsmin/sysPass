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

use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\Vault;
use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName;
use SP\Domain\Account\Dtos\PublicLinkKey;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\AccountHistoryService;
use SP\Domain\Account\Services\AccountAcl;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Ports\PublicLinkService;
use SP\Domain\Account\Models\Account;
use SP\Domain\Account\Models\AccountHistory;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Account\Models\PublicLink;
use SP\Domain\Category\Models\Category;
use SP\Domain\Client\Models\Client;
use SP\Domain\Common\Adapters\SerializedPayloadRewriter;
use SP\Domain\Common\Models\Item;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Database\Ports\DatabaseUtilInterface;
use SP\Infrastructure\Database\QueryData;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\AccountDataGenerator;
use SP\Tests\Generators\CategoryGenerator;
use SP\Tests\Generators\ClientGenerator;
use SP\Tests\Generators\PublicLinkDataGenerator;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\InjectConfigParam;
use SP\Tests\InjectCrypt;
use SP\Tests\InjectVault;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;
use function DI\get;

/**
 * Class AccountTest
 */
#[Group('integration')]
#[InjectVault]
class AccountTest extends IntegrationTestCase
{
    private ?bool $legacyWikiEnabled    = null;
    private ?string $wikiSearchUrl      = null;
    private bool  $filesEnabled         = false;
    private bool  $accountExpireEnabled = false;
    private ?bool $optionalActions      = null;
    private ?bool $accountLink          = null;
    private ?bool $sortViews            = null;

    protected function getConfigData(): array
    {
        $config = parent::getConfigData();

        if ($this->legacyWikiEnabled !== null) {
            $config = array_merge($config, [
                'isWikiEnabled' => true,
                'isDokuwikiEnabled' => $this->legacyWikiEnabled,
                'getWikiFilter' => ['Wiki'],
                'getWikiPageurl' => 'https://wiki.example.test/page/',
            ]);
        }

        if ($this->wikiSearchUrl !== null) {
            $config['getWikiSearchurl'] = $this->wikiSearchUrl;
        }

        if ($this->filesEnabled) {
            $config = array_merge($config, [
                'isFilesEnabled' => true,
                'getFilesAllowedSize' => 1024,
                'getFilesAllowedExts' => ['TXT', 'PNG'],
            ]);
        }

        if ($this->accountExpireEnabled) {
            $config['isAccountExpireEnabled'] = true;
        }

        return $config;
    }

    protected function setUp(): void
    {
        $this->legacyWikiEnabled = null;
        $this->wikiSearchUrl = null;
        $this->filesEnabled = false;
        $this->accountExpireEnabled = false;
        $this->optionalActions = null;
        $this->accountLink = null;
        $this->sortViews = null;
        parent::setUp();

        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            $statement = $queryData->getQuery()->getStatement();

            if (str_contains($statement, "SELECT\n    `Account`.`id`\nFROM\n    `Account`")) {
                return new QueryResult([new Simple(['id' => 1])]);
            }

            return $this->resolveDatabaseQuery($queryData);
        };
    }

    protected function getUserDataDto(): UserDto
    {
        $overrides = ['topNavbar' => true];

        if ($this->optionalActions !== null) {
            $overrides['optionalActions'] = $this->optionalActions;
            $overrides['resultsAsCards'] = false;
        }

        if ($this->accountLink !== null) {
            $overrides['accountLink'] = $this->accountLink;
        }

        if ($this->sortViews !== null) {
            $overrides['sortViews'] = $this->sortViews;
        }

        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData()->mutate($overrides);
        return parent::getUserDataDto()->mutate([
            'id' => self::$faker->numberBetween(1, 999),
            'userGroupId' => self::$faker->numberBetween(1, 999),
            'preferences' => $userPreferences,
        ]);
    }

    protected function getUserProfile(): ProfileData
    {
        return new ProfileData(
            [
                'accAdd' => true,
                'accViewPass' => true,
                'accViewHistory' => true,
                'accDelete' => true
            ]
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewPassHistory')]
    #[InjectCrypt]
    public function viewPassHistory()
    {
        $accountGenerator = AccountDataGenerator::factory();
        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountGenerator->buildAccount()->mutate(['id' => 1, 'parentId' => 0])])
        );
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    $accountGenerator->buildAccountDataView()
                                )->mutate(['accountId' => 1, 'parentId' => 0])
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                [
                    'r' => sprintf(
                        "account/viewPassHistory/id/%d",
                        self::$faker->randomNumber(3)
                    )
                ]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewPass')]
    #[InjectCrypt]
    public function viewPass()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )->mutate(['parentId' => 0])
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                [
                    'r' => sprintf(
                        "account/viewPass/id/%d",
                        self::$faker->randomNumber(3)
                    )
                ]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLink')]
    public function viewLink()
    {
        $account = serialize(Simple::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount()));
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $vault->getSerialized()
                                                 ]
                                             );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLinkEscapedPassword')]
    public function viewLinkEscapesPassword(): void
    {
        $payload = '"><script>alert(1)</script>';
        $properties = AccountDataGenerator::factory()
                                          ->buildAccount()
                                          ->toArray(includeOuter: true);
        $properties['pass'] = $payload;

        $account = serialize(new Simple($properties));
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $vault->getSerialized()
                                                 ]
                                             );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unauthenticatedAccountMutationRoutesProvider(): array
    {
        return [
            'saveDelete' => ['account/saveDelete/100', 'delete'],
            'saveEdit' => ['account/saveEdit/100', 'update'],
            'saveEditPass' => ['account/saveEditPass/100', 'editPassword'],
            'saveEditRestore' => ['account/saveEditRestore/1/100', 'restoreModified'],
        ];
    }

    /**
     * @return array<string, array{string, string, int[]}>
     */
    public static function accountMutationActionsProvider(): array
    {
        return [
            'saveDelete' => ['account/saveDelete/100', 'delete', [AclActionsInterface::ACCOUNT_DELETE]],
            'saveEdit' => ['account/saveEdit/100', 'update', [AclActionsInterface::ACCOUNT_EDIT]],
            'saveEditPass' => ['account/saveEditPass/100', 'editPassword', [AclActionsInterface::ACCOUNT_EDIT_PASS]],
            'saveEditRestoreWithoutEdit' => [
                'account/saveEditRestore/1/100',
                'restoreModified',
                [AclActionsInterface::ACCOUNT_EDIT],
            ],
            'saveEditRestoreWithoutViewHistory' => [
                'account/saveEditRestore/1/100',
                'restoreModified',
                [AclActionsInterface::ACCOUNT_HISTORY_VIEW],
            ],
            'saveEditRestoreWithoutEditRestore' => [
                'account/saveEditRestore/1/100',
                'restoreModified',
                [AclActionsInterface::ACCOUNT_EDIT_RESTORE],
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function accountMutationRepositoryMethodsProvider(): array
    {
        return [
            'saveDelete' => ['account/saveDelete/100', 'delete'],
            'saveEdit' => ['account/saveEdit/100', 'update'],
            'saveEditPass' => ['account/saveEditPass/100', 'editPassword'],
            'saveEditRestore' => ['account/saveEditRestore/1/100', 'restoreModified'],
        ];
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[DataProvider('unauthenticatedAccountMutationRoutesProvider')]
    public function unauthenticatedAccountMutationsAreRejected(string $route, string $serviceMethod): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method($serviceMethod);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => $route]),
            [
                Context::class => $this->getUnauthenticatedContext(),
                AccountService::class => $accountService,
            ]
        );

        IntegrationTestCase::runApp($container);

        if ($serviceMethod === 'delete' || $route === 'account/saveEdit/100') {
            $response = $container->get(\Klein\Response::class);
            self::assertSame(302, $response->code());
            self::assertStringContainsString('r=login', (string)$response->headers()->get('Location'));
        }

        $this->expectOutputString('');
    }

    #[Test]
    public function unauthenticatedDeleteWithJsonAcceptReturnsSessionEnvelope(): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('delete');

        $request = self::buildRequest(
            'post',
            'index.php',
            [],
            ['r' => 'account/saveDelete/100'],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
        $container = $this->buildContainer($request, [
            Context::class => $this->getUnauthenticatedContext(),
            AccountService::class => $accountService,
        ]);

        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR));
        $this->expectOutputString($response->body());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[DataProvider('accountMutationActionsProvider')]
    public function accountMutationWithoutActionIsRejected(
        string $route,
        string $serviceMethod,
        array  $actions
    ): void {
        $acl = $this->createMock(AclInterface::class);
        $acl->method('checkUserAccess')
            ->willReturnCallback(static fn(int $actionId) => !in_array($actionId, $actions, true));

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method($serviceMethod);
        $accountService->expects(self::never())->method('isVisible');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => $route]),
            [
                AclInterface::class => $acl,
                AccountService::class => $accountService,
            ]
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"ERROR","description":"You don\'t have permission to do this operation","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function accountCreateWithoutActionIsRejected(): void
    {
        $password = self::$faker->password();

        $acl = $this->createMock(AclInterface::class);
        $acl->method('checkUserAccess')
            ->willReturnCallback(
                static fn(int $actionId) => $actionId !== AclActionsInterface::ACCOUNT_CREATE
            );

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('create');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveCreate'],
                [
                    'name' => 'Denied Create Attempt',
                    'login' => 'denied-create',
                    'client_id' => 1,
                    'category_id' => 1,
                    'password' => $password,
                    'password_repeat' => $password,
                ]
            ),
            [
                AclInterface::class => $acl,
                AccountService::class => $accountService,
            ]
        );

        IntegrationTestCase::runApp($container);

        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        $this->expectOutputString(
            '{"status":"ERROR","description":"You don\'t have permission to do this operation","data":null}'
        );
    }

    #[Test]
    #[TestWith(['account/saveCreate', false], 'anonymous')]
    #[TestWith(['account/saveCreate', true], 'incomplete authentication')]
    #[TestWith(['account/saveCopy', false], 'anonymous copy')]
    #[TestWith(['account/saveCopy', true], 'incomplete copy authentication')]
    public function accountCreateRequiresCompletedSession(string $route, bool $loggedIn): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('create');

        $request = self::buildRequest(
            'post',
            'index.php',
            ['r' => $route],
            [
                'name' => 'Synthetic Session Denied Account',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'synthetic-only',
                'password_repeat' => 'synthetic-only',
            ],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
        $container = $this->buildContainer($request, [
            Context::class => $this->getUnauthenticatedContext($loggedIn),
            AccountService::class => $accountService,
        ]);
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR));
        $this->expectOutputString($response->body());
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function copyFormRequiresCompletedSession(bool $loggedIn): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('getByIdEnriched');

        $request = self::buildRequest(
            'get',
            'index.php',
            ['r' => 'account/copy/1', 'isAjax' => '1'],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
        $container = $this->buildContainer($request, [
            Context::class => $this->getUnauthenticatedContext($loggedIn),
            AccountService::class => $accountService,
        ]);
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR));
        $this->expectOutputString($response->body());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function accountCopyWithoutActionIsRejected(): void
    {
        $password = self::$faker->password();

        $acl = $this->createMock(AclInterface::class);
        $acl->method('checkUserAccess')
            ->willReturnCallback(
                static fn(int $actionId) => $actionId !== AclActionsInterface::ACCOUNT_CREATE
            );

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('create');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveCopy'],
                [
                    'name' => 'Denied Copy Attempt',
                    'login' => 'denied-copy',
                    'client_id' => 1,
                    'category_id' => 1,
                    'password' => $password,
                    'password_repeat' => $password,
                ]
            ),
            [
                AclInterface::class => $acl,
                AccountService::class => $accountService,
            ]
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"ERROR","description":"You don\'t have permission to do this operation","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[DataProvider('accountMutationRepositoryMethodsProvider')]
    public function accountMutationWithoutVisibilityIsRejected(string $route, string $repositoryMethod): void
    {
        $accountRepository = $this->createMock(AccountRepository::class);
        $accountRepository->method('isVisible')->willReturn(false);
        $accountRepository->expects(self::never())->method($repositoryMethod);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => $route]),
            [AccountRepository::class => $accountRepository]
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"ERROR","description":"You don\'t have permission to access this account","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function serviceRejectsInvisibleAccountMutations(): void
    {
        $accountRepository = $this->createMock(AccountRepository::class);
        $accountRepository->method('isVisible')->willReturn(false);
        $accountRepository->expects(self::never())->method('delete');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php'),
            [AccountRepository::class => $accountRepository]
        );

        $this->expectException(AccountPermissionException::class);

        $container->get(AccountService::class)->delete(100);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLink')]
    public function viewLinkWithoutLogin(): void
    {
        $account = serialize(Simple::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount()));
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $vault->getSerialized()
                                                 ]
                                             );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()]),
            [Context::class => $this->getUnauthenticatedContext()]
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLink')]
    public function viewLinkLegacyPayload()
    {
        $account = serialize(Simple::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount()));
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $legacyPayload = SerializedPayloadRewriter::rewrite(
            $vault->getSerialized(),
            [
                Vault::class => 'SP\Core\Crypt\Vault',
                Crypt::class => 'SP\Core\Crypt\Crypt',
            ]
        );

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $legacyPayload
                                                 ]
                                             );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()]),
            [DatabaseUtilInterface::class => $this->databaseUtilStub()]
        );

        IntegrationTestCase::runApp($container);

        self::assertSame($legacyPayload, $publicLink->getData());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    public static function unavailablePublicLinks(): array
    {
        return [
            'expired' => [-60, 0, 3],
            'exhausted' => [60, 3, 3],
        ];
    }

    #[Test]
    public function unreadableVaultAfterParsingDoesNotRecordViewBeforeFailure(): void
    {
        $correctKey = new PublicLinkKey($this->passwordSalt);
        $wrongKey = new PublicLinkKey($this->passwordSalt);
        $payload = serialize(new Simple(['name' => 'synthetic-account-marker']));
        $vault = Vault::factory(new Crypt())->saveData($payload, $wrongKey->getKey());
        $link = $this->buildPublicLinkWithPayload($vault->getSerialized())->mutate(['hash' => $correctKey->getHash()]);
        $service = $this->createMock(PublicLinkService::class);
        $service->method('getByHash')->willReturn($link);
        $service->method('getPublicLinkKey')->willReturn($correctKey);
        $service->expects(self::never())->method('addLinkView');
        $accounts = $this->createMock(AccountService::class);
        $accounts->expects(self::never())->method('incrementViewCounter');
        $accounts->expects(self::never())->method('incrementDecryptCounter');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . $correctKey->getHash()]),
            [PublicLinkService::class => $service, AccountService::class => $accounts,
                DatabaseUtilInterface::class => $this->databaseUtilStub(), Context::class => $this->getUnauthenticatedContext()]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertStringNotContainsString('synthetic-account-marker', $output);
        self::assertSame(500, $container->get(\Klein\Response::class)->code());
    }

    #[Test]
    public function failedAtomicViewUpdateDoesNotExposeAccountOrIncrementAccountCounters(): void
    {
        $key = new PublicLinkKey($this->passwordSalt);
        $accountModel = AccountDataGenerator::factory()->buildAccountDataView();
        $payload = serialize(
            new Simple(
                array_merge(
                    $accountModel->toArray(),
                    [
                        'name' => 'synthetic-account-marker',
                        'pass' => 'synthetic-secret',
                        'key' => '',
                    ]
                )
            )
        );
        $vault = Vault::factory(new Crypt())->saveData($payload, $key->getKey());
        $link = $this->buildPublicLinkWithPayload($vault->getSerialized())->mutate(['hash' => $key->getHash()]);
        $service = $this->createMock(PublicLinkService::class);
        $service->method('getByHash')->willReturn($link);
        $service->method('getPublicLinkKey')->willReturn($key);
        $service->expects(self::once())->method('addLinkView')->willReturn(false);
        $accounts = $this->createMock(AccountService::class);
        $accounts->expects(self::never())->method('incrementViewCounter');
        $accounts->expects(self::never())->method('incrementDecryptCounter');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . $key->getHash()]),
            [PublicLinkService::class => $service, AccountService::class => $accounts,
                DatabaseUtilInterface::class => $this->databaseUtilStub(), Context::class => $this->getUnauthenticatedContext()]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertStringNotContainsString('synthetic-account-marker', $output);
        self::assertStringNotContainsString('synthetic-secret', $output);
        self::assertStringContainsString('permission to access this page', $output);
        self::assertSame(200, $container->get(\Klein\Response::class)->code());
    }

    #[Test]
    public function generatedPublicLinkForAnonymousVisitorReachesHashLookup(): void
    {
        $hash = str_repeat('a', 64);
        $url = \SP\Domain\Account\Services\PublicLink::getLinkForHash('http://localhost', $hash);
        self::assertSame('http://localhost/index.php?r=account/viewLink/' . $hash, $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $service = $this->createMock(PublicLinkService::class);
        $service->expects(self::once())->method('getByHash')->with($hash)
            ->willReturn($this->buildPublicLinkWithPayload('')->mutate(['dateExpire' => time() - 60]));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', $params),
            [PublicLinkService::class => $service, Context::class => $this->getUnauthenticatedContext(),
                DatabaseUtilInterface::class => $this->databaseUtilStub()]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        self::assertStringContainsString('permission to access this page', $output);
    }

    #[Test]
    #[DataProvider('unavailablePublicLinks')]
    public function unavailablePublicLinkDoesNotRecordAView(int $expiryOffset, int $views, int $maximum): void
    {
        $link = $this->buildPublicLinkWithPayload('synthetic-unavailable-payload')->mutate([
            'dateExpire' => time() + $expiryOffset,
            'countViews' => $views,
            'maxCountViews' => $maximum,
        ]);
        $service = $this->createMock(PublicLinkService::class);
        $service->method('getByHash')->willReturn($link);
        $service->expects(self::never())->method('addLinkView');
        $accounts = $this->createMock(AccountService::class);
        $accounts->expects(self::never())->method('incrementViewCounter');
        $accounts->expects(self::never())->method('incrementDecryptCounter');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()]),
            [PublicLinkService::class => $service, AccountService::class => $accounts,
                DatabaseUtilInterface::class => $this->databaseUtilStub(), Context::class => $this->getUnauthenticatedContext()]
        );

        ob_start();
        self::runApp($container);
        $output = ob_get_clean();

        self::assertStringContainsString('permission to access this page', $output);
        self::assertStringNotContainsString('synthetic-unavailable-payload', $output);
    }

    #[Test]
    #[BodyChecker('outputCheckerViewLinkError')]
    public function viewLinkUnreadablePayload()
    {
        $payload = 'not-a-serialized-payload';
        $publicLink = $this->buildPublicLinkWithPayload($payload);

        $publicLinkService = $this->createMock(PublicLinkService::class);
        $publicLinkService->method('getByHash')->willReturn($publicLink);
        $publicLinkService->expects(self::never())->method('addLinkView');

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('incrementViewCounter');
        $accountService->expects(self::never())->method('incrementDecryptCounter');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()]),
            [
                PublicLinkService::class => $publicLinkService,
                AccountService::class => $accountService,
                DatabaseUtilInterface::class => $this->databaseUtilStub(),
            ]
        );

        IntegrationTestCase::runApp($container);

        self::assertSame($payload, $publicLink->getData());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLinkError')]
    public function viewLinkEmptyPayload()
    {
        $payload = '';
        $publicLink = $this->buildPublicLinkWithPayload($payload);

        $publicLinkService = $this->createMock(PublicLinkService::class);
        $publicLinkService->method('getByHash')->willReturn($publicLink);
        $publicLinkService->expects(self::never())->method('addLinkView');

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('incrementViewCounter');
        $accountService->expects(self::never())->method('incrementDecryptCounter');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()]),
            [
                PublicLinkService::class => $publicLinkService,
                AccountService::class => $accountService,
                DatabaseUtilInterface::class => $this->databaseUtilStub(),
            ]
        );

        IntegrationTestCase::runApp($container);

        self::assertSame($payload, $publicLink->getData());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewHistory')]
    public function viewHistoryWithNoEditDate(): void
    {
        $history = AccountDataGenerator::factory()->buildAccountHistoryData()->mutate([
            'dateEdit' => null,
            'isDeleted' => 1,
            'parentId' => 0,
            'userName' => self::$faker->userName(),
            'userGroupName' => self::$faker->userName(),
            'userEditName' => self::$faker->userName(),
            'userEditLogin' => self::$faker->userName(),
        ]);
        $this->addDatabaseMapperResolver(AccountHistory::class, new QueryResult([$history]));
        $this->addDatabaseMapperResolver(Item::class, new QueryResult([
            new Item(['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]),
        ]));
        $container = $this->buildContainer(IntegrationTestCase::buildRequest(
            'get', 'index.php', ['r' => 'account/viewHistory/id/' . self::$faker->randomNumber(3)]
        ));
        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function viewHistoryPassesValidEditDateToAcl(): void
    {
        $date = '2024-02-10 12:34:56';
        $history = AccountDataGenerator::factory()->buildAccountHistoryData()->mutate([
            'dateEdit' => $date,
            'name' => 'Synthetic History Snapshot',
            'isDeleted' => 1,
            'parentId' => 0,
            'userName' => self::$faker->userName(),
            'userGroupName' => self::$faker->userName(),
            'userEditName' => self::$faker->userName(),
            'userEditLogin' => self::$faker->userName(),
        ]);
        $this->addDatabaseMapperResolver(AccountHistory::class, new QueryResult([$history]));
        $this->addDatabaseMapperResolver(Item::class, new QueryResult([
            new Item(['id' => 1, 'name' => 'Synthetic item']),
        ]));
        $permission = new AccountPermission(AclActionsInterface::ACCOUNT_HISTORY_VIEW, true);
        $permission->setCompiledAccountAccess(true)->setResultView(true);
        $acl = $this->createMock(AccountAclService::class);
        $acl->expects(self::once())->method('getAcl')->with(
            AclActionsInterface::ACCOUNT_HISTORY_VIEW,
            self::callback(static fn(AccountAclDto $dto) => $dto->getDateEdit() === strtotime($date)),
            true
        )->willReturn($permission);
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewHistory/1', 'isAjax' => '1']),
            [AccountAclService::class => $acl]
        );
        IntegrationTestCase::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        $this->outputCheckerViewHistory($response->body());
        self::assertStringContainsString('Synthetic History Snapshot', $response->body());
        $this->expectOutputString($response->body());
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function viewHistoryRequiresCompletedSession(bool $loggedIn): void
    {
        $historyService = $this->createMock(AccountHistoryService::class);
        $historyService->expects(self::never())->method('getById');

        $request = self::buildRequest(
            'get',
            'index.php',
            ['r' => 'account/viewHistory/1', 'isAjax' => '1'],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
        $container = $this->buildContainer($request, [
            Context::class => $this->getUnauthenticatedContext($loggedIn),
            AccountHistoryService::class => $historyService,
        ]);
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR));
        $this->expectOutputString($response->body());
    }

    #[Test]
    public function viewHistoryRequiresHistoryPermission(): void
    {
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminAcc' => false, 'isAdminApp' => false]),
            'getUserProfile' => (new ProfileData())->setAccView(true)->setAccViewHistory(false),
        ]);
        $historyService = $this->createMock(AccountHistoryService::class);
        $historyService->expects(self::never())->method('getById');

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/viewHistory/42', 'isAjax' => '1']),
            [
                Context::class => $context,
                AclInterface::class => autowire(Acl::class),
                AccountHistoryService::class => $historyService,
            ]
        );
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(403, $response->code());
        self::assertSame('1', $response->headers()->get('X-SysPass-Access-Denied'));
        self::assertStringContainsString('access-denied-title', $response->body());
        $this->expectOutputString($response->body());
    }

    #[Test]
    public function viewHistoryRejectsMissingSnapshot(): void
    {
        $this->addDatabaseMapperResolver(AccountHistory::class, new QueryResult([]));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/viewHistory/42', 'isAjax' => '1'])
        );
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(500, $response->code());
        self::assertSame("Error while retrieving account's data", $response->body());
        $this->expectOutputString($response->body());
    }

    public static function malformedHistoryEditDates(): array
    {
        return [['not-a-date', false], ["2024-02-10 12:34:56\0", false], ['not-a-date', true]];
    }

    #[Test]
    #[DataProvider('malformedHistoryEditDates')]
    public function viewHistoryRejectsMalformedEditDateBeforeAcl(string $date, bool $ajax): void
    {
        $history = AccountDataGenerator::factory()->buildAccountHistoryData()->mutate(['dateEdit' => $date]);
        $this->addDatabaseMapperResolver(AccountHistory::class, new QueryResult([$history]));
        $acl = $this->createMock(AccountAclService::class);
        $acl->expects(self::never())->method('getAcl');
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewHistory/id/1', 'isAjax' => (int)$ajax]),
            [AccountAclService::class => $acl]
        );
        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(403, $container->get(\Klein\Response::class)->code());
        self::assertStringContainsString('access-denied-title', $output);
        self::assertStringContainsString("You don't have permission to access this page. Contact your administrator if you believe you should have access.", $output);
        self::assertStringContainsString('access-denied-back', $output);
        if ($ajax) {
            self::assertStringNotContainsString('<!DOCTYPE html>', $output);
        } else {
            self::assertStringContainsString('<!DOCTYPE html>', $output);
        }
    }

    #[Test]
    #[BodyChecker('outputCheckerViewHistory')]
    public function viewHistory()
    {
        $accountHistory = AccountDataGenerator::factory()
                                              ->buildAccountHistoryData()
                                              ->mutate([
                                                           'isDeleted' => 1,
                                                           'parentId' => 0,
                                                           'userName' => self::$faker->userName(),
                                                           'userGroupName' => self::$faker->userName(),
                                                           'userEditName' => self::$faker->userName(),
                                                           'userEditLogin' => self::$faker->userName(),
                                                       ]);
        $this->addDatabaseMapperResolver(
            AccountHistory::class,
            new QueryResult([$accountHistory])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/viewHistory/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerView')]
    public function view()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()->mutate(['parentId' => 0])])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/view/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function search()
    {
        $accountSearchView = AccountDataGenerator::factory()->buildAccountSearchView();

        $this->addDatabaseMapperResolver(
            AccountSearchView::class,
            QueryResult::withTotalNumRows([$accountSearchView], 1)
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/search'],
                ['search' => $accountSearchView->getName()]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    public static function wikiSearchCases(): array
    {
        return [
            'legacy enabled' => [true, 'Wiki Account', true],
            'legacy disabled' => [false, 'Wiki Account', true],
            'nonmatching' => [true, 'Other Account', false],
        ];
    }

    public static function searchPagerCases(): array
    {
        return [
            'first page' => [0, 1, 'Showing 1–1 of 2 accounts', 'Page 1 of 2', ['next' => 'chevron_right', 'last' => 'last_page']],
            'second page' => [1, 0, 'Showing 2–2 of 2 accounts', 'Page 2 of 2', ['first' => 'first_page', 'prev' => 'chevron_left']],
        ];
    }

    #[Test]
    #[DataProvider('searchPagerCases')]
    public function searchPagerRendersControls(
        int $start,
        int $target,
        string $expectedSummary,
        string $expectedPage,
        array $icons
    ): void {
        $account = AccountDataGenerator::factory()->buildAccountSearchView();
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 2));
        $container = $this->buildContainer(self::buildRequest('get', 'index.php', [
            'r' => 'account/search',
            'rpp' => 1,
            'start' => $start,
        ]), [
            ThemeIconsInterface::class =>
                require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
        ]);

        ob_start();
        self::runApp($container);
        $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $output['status']);

        $pager = (new Crawler($output['data']['html']))->filterXPath('//div[@id="search-pager-bottom"]');
        self::assertStringNotContainsString('@ 0s', $pager->text());
        self::assertStringNotContainsString('(1)', $pager->text());
        self::assertStringNotContainsString('Filter ON', $pager->text());
        self::assertSame($expectedSummary, trim($pager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__summary ")]')->text()));
        self::assertSame($expectedPage, trim($pager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__pages ")]')->text()));
        foreach ($icons as $direction => $glyph) {
            $button = $pager->filterXPath(sprintf('.//button[@id="btn-pager-%s"]', $direction));
            self::assertCount(1, $button);
            self::assertSame('button', $button->attr('type'));
            self::assertSame((string)$target, $button->attr('data-start'));
            self::assertNotEmpty($button->attr('aria-label'));
            self::assertSame($glyph, trim($button->filterXPath('.//i')->text()));
        }
    }

    #[Test]
    public function searchPagerSummaryAndHiddenFilterIndicator(): void
    {
        $account1 = AccountDataGenerator::factory()->buildAccountSearchView();
        $account2 = AccountDataGenerator::factory()->buildAccountSearchView();

        $runSearch = function (array $params, ?bool $sortViews = null) use ($account1, $account2): Crawler {
            $this->sortViews = $sortViews;
            $this->addDatabaseMapperResolver(
                AccountSearchView::class,
                QueryResult::withTotalNumRows([$account1, $account2], 2)
            );
            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php', array_merge(['r' => 'account/search', 'rpp' => 10], $params)),
                [
                    ThemeIconsInterface::class =>
                        require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
                ]
            );

            ob_start();
            self::runApp($container);
            $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $output['status']);

            return new Crawler($output['data']['html']);
        };

        $defaultCrawler = $runSearch([], false);
        $defaultPager = $defaultCrawler->filterXPath('//div[@id="search-pager-bottom"]');
        self::assertSame('Showing 1–2 of 2 accounts', trim($defaultPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__summary ")]')->text()));
        self::assertSame('Page 1 of 1', trim($defaultPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__pages ")]')->text()));
        self::assertCount(0, $defaultPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__filter ")]'));
        self::assertCount(0, $defaultPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__indicator ")]'));

        $filteredCrawler = $runSearch(['search' => 'db', 'skey' => 2, 'sorder' => 0, 'searchfav' => 1], false);
        $filteredPager = $filteredCrawler->filterXPath('//div[@id="search-pager-bottom"]');
        self::assertCount(0, $filteredPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__filter ")]'));
        self::assertCount(0, $filteredPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__indicator ")]'));
        self::assertStringNotContainsString('Filter ON', $filteredPager->text());

        $sortViewsCrawler = $runSearch([], true);
        $sortViewsPager = $sortViewsCrawler->filterXPath('//div[@id="search-pager-bottom"]');
        self::assertSame(
            'Sorted by views',
            trim($sortViewsPager->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__indicator ")]')->text())
        );
        self::assertStringNotContainsString('Filter ON', $sortViewsPager->text());

        $sortViewsOverriddenCrawler = $runSearch(['skey' => 1, 'sorder' => 0], true);
        self::assertCount(
            0,
            $sortViewsOverriddenCrawler->filterXPath('//div[@id="search-pager-bottom"]//*[contains(concat(" ", normalize-space(@class), " "), " sp-pager__indicator ")]')
        );
    }

    #[Test]
    public function indexSearchBoxRendersMinimalToolbarAndAclCreateCta(): void
    {
        $account = AccountDataGenerator::factory()->buildAccountSearchView();
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $aclAllowCreate = self::createStub(AclInterface::class);
        $aclAllowCreate->method('getRouteFor')->willReturnCallback(
            static fn(int $action): string => match ($action) {
                AclActionsInterface::ACCOUNT_SEARCH => 'account/search',
                AclActionsInterface::ACCOUNT_FAVORITE_ADD => 'account/addFavorite',
                AclActionsInterface::ACCOUNT_FAVORITE_DELETE => 'account/deleteFavorite',
                AclActionsInterface::ACCOUNT_VIEW => 'account/view',
                AclActionsInterface::ACCOUNT_CREATE => 'account/create',
                default => '',
            }
        );
        $aclAllowCreate->method('checkUserAccess')->willReturn(true);

        $container = $this->buildContainer(self::buildRequest('get', 'index.php', [
            'r' => 'account/index',
        ]), [
            AclInterface::class => $aclAllowCreate,
            ThemeIconsInterface::class =>
                require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
        ]);

        ob_start();
        self::runApp($container);
        $html = ob_get_clean();
        $crawler = new Crawler($html);

        $searchBox = $crawler->filterXPath('//div[@id="searchbox"]');
        self::assertCount(1, $searchBox);
        self::assertStringNotContainsString('shadow', (string)$searchBox->attr('class'));
        self::assertSame('All clients', trim($crawler->filterXPath('//select[@id="client"]/option[@value=""]')->text()));
        self::assertSame('All categories', trim($crawler->filterXPath('//select[@id="category"]/option[@value=""]')->text()));
        self::assertNotSame('', trim($crawler->filterXPath('//span[@id="txt-slider"]')->text()));

        $filtersBtn = $crawler->filterXPath('//button[@id="btn-filters" and @type="button" and @aria-expanded]');
        self::assertCount(1, $filtersBtn);
        self::assertSame('false', $filtersBtn->attr('aria-expanded'));
        self::assertStringNotContainsString('is-active', (string)$filtersBtn->attr('class'));
        self::assertSame('expand_more', trim($filtersBtn->filterXPath('.//i[contains(concat(" ", normalize-space(@class), " "), " sp-filter-toggle__chevron ")]')->text()));

        $favBtn = $crawler->filterXPath('//button[@id="btn-favorite" and @aria-pressed]');
        self::assertCount(1, $favBtn);
        self::assertSame('false', $favBtn->attr('aria-pressed'));
        self::assertNull($favBtn->attr('title'));
        self::assertCount(0, $favBtn->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-color-text--warning ")]'));
        self::assertSame('0', $crawler->filterXPath('//input[@name="searchfav"]')->attr('value'));

        $resetBtn = $crawler->filterXPath('//button[@id="btn-reset"]');
        self::assertCount(1, $resetBtn);
        self::assertNull($resetBtn->attr('title'));
        self::assertStringContainsString('Clear filters', $resetBtn->text());
        self::assertCount(1, $searchBox->filterXPath('.//p[@id="search-results-status" and @role="status" and @aria-live="polite" and @aria-atomic="true"]'));
        self::assertCount(1, $crawler->filterXPath('//button[@id="btn-search-create" and @data-route="account/create"]'));

        $aclDenyCreate = self::createStub(AclInterface::class);
        $aclDenyCreate->method('getRouteFor')->willReturnCallback(
            static fn(int $action): string => match ($action) {
                AclActionsInterface::ACCOUNT_SEARCH => 'account/search',
                AclActionsInterface::ACCOUNT_FAVORITE_ADD => 'account/addFavorite',
                AclActionsInterface::ACCOUNT_FAVORITE_DELETE => 'account/deleteFavorite',
                AclActionsInterface::ACCOUNT_VIEW => 'account/view',
                AclActionsInterface::ACCOUNT_CREATE => 'account/create',
                default => '',
            }
        );
        $aclDenyCreate->method('checkUserAccess')->willReturnCallback(
            static fn(int $action): bool => $action !== AclActionsInterface::ACCOUNT_CREATE
        );

        $deniedContainer = $this->buildContainer(self::buildRequest('get', 'index.php', [
            'r' => 'account/index',
        ]), [
            AclInterface::class => $aclDenyCreate,
            ThemeIconsInterface::class =>
                require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
        ]);

        ob_start();
        self::runApp($deniedContainer);
        $deniedCrawler = new Crawler(ob_get_clean());
        self::assertCount(0, $deniedCrawler->filterXPath('//button[@id="btn-search-create"]'));
    }

    #[Test]
    public function indexSearchBoxHarmonizesActiveFavoriteAndSelectedTagsWithoutExpandingDrawer(): void
    {
        $account = AccountDataGenerator::factory()->buildAccountSearchView();
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $tagService = self::createStub(\SP\Domain\Tag\Ports\TagService::class);
        $tagService->method('getAll')->willReturn([
            new Item(['id' => 11, 'name' => 'prod']),
            new Item(['id' => 12, 'name' => 'db']),
        ]);

        $container = $this->buildContainer(self::buildRequest('get', 'index.php', [
            'r' => 'account/index',
            'searchfav' => '1',
            'tags' => [11],
        ]), [
            \SP\Domain\Tag\Ports\TagService::class => $tagService,
            ThemeIconsInterface::class =>
                require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
        ]);

        ob_start();
        self::runApp($container);
        $crawler = new Crawler(ob_get_clean());

        $favBtn = $crawler->filterXPath('//button[@id="btn-favorite"]');
        self::assertSame('true', $favBtn->attr('aria-pressed'));
        self::assertStringContainsString('is-active', (string)$favBtn->attr('class'));
        self::assertCount(0, $favBtn->filterXPath('.//*[contains(concat(" ", normalize-space(@class), " "), " sp-color-text--warning ")]'));
        self::assertSame('1', $crawler->filterXPath('//input[@name="searchfav"]')->attr('value'));

        $filtersBtn = $crawler->filterXPath('//button[@id="btn-filters"]');
        self::assertSame('false', $filtersBtn->attr('aria-expanded'));
        self::assertStringContainsString('is-active', (string)$filtersBtn->attr('class'));

        $chips = $crawler->filterXPath('//div[@id="search-selected-tags"]//button[@type="button" and contains(concat(" ", normalize-space(@class), " "), " sp-selected-tag ")]');
        self::assertCount(1, $chips);
        self::assertSame('11', $chips->attr('data-tag-id'));
        self::assertStringContainsString('prod', $chips->text());
    }

    #[Test]
    public function searchRowsRenderFlatStructureTagsUnderNameAndButtonActions(): void
    {
        $this->optionalActions = false;

        $generated = AccountDataGenerator::factory()->buildAccountSearchView();
        $account = new AccountSearchView(array_merge($generated->toArray(null, null, true), [
            'id' => 77,
            'name' => 'Production Database Primary',
            'clientName' => 'Acme Corp',
            'categoryName' => 'Database',
            'login' => 'db_admin',
            'notes' => 'Cluster endpoint notes',
            'num_files' => 2,
            'passDateChange' => time() - 3600,
            'parentId' => null,
        ]));
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $permission = new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH);
        $permission->setResultView(true);
        $permission->setShowView(true);
        $permission->setShowViewPass(true);
        $permission->setShowEdit(true);
        $permission->setShowCopy(true);
        $permission->setShowDelete(true);
        $acl = self::createStub(AccountAclService::class);
        $acl->method('getForSearch')->willReturn([77 => $permission]);

        $tagRepo = self::createStub(\SP\Domain\Account\Ports\AccountToTagRepository::class);
        $tagRepo->method('getTagsByAccountId')->willReturn(new QueryResult([
            new Item(['id' => 11, 'name' => 'prod']),
            new Item(['id' => 12, 'name' => 'db']),
        ]));

        $favService = self::createStub(\SP\Domain\Account\Ports\AccountToFavoriteService::class);
        $favService->method('getForUserId')->willReturnCallback(static fn(int $userId): array => [
            (object)['accountId' => 77, 'userId' => $userId],
        ]);

        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'account/search']),
            [
                AccountAclService::class => $acl,
                \SP\Domain\Account\Ports\AccountToTagRepository::class => $tagRepo,
                \SP\Domain\Account\Ports\AccountToFavoriteService::class => $favService,
                ThemeIconsInterface::class =>
                    require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
            ]
        );

        ob_start();
        self::runApp($container);
        $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $output['status']);

        $crawler = new Crawler($output['data']['html']);
        self::assertCount(5, $crawler->filterXPath('//div[@id="data-search-header"]//li[@role="columnheader" and @aria-sort]'));
        self::assertCount(5, $crawler->filterXPath('//div[@id="data-search-header"]//button[starts-with(@id, "btn-order-")]'));
        self::assertCount(0, $crawler->filterXPath('//div[@id="data-search-header"]//*[contains(concat(" ", normalize-space(@class), " "), " sp-sort-arrows ") or contains(concat(" ", normalize-space(@class), " "), " sort-down ") or contains(concat(" ", normalize-space(@class), " "), " sort-up ")]'));

        $row = $crawler->filterXPath('//div[@id="search-rows"]//div[contains(concat(" ", normalize-space(@class), " "), " account-label ")]');
        self::assertCount(1, $row);
        self::assertStringNotContainsString('shadow', (string)$row->attr('class'));
        self::assertCount(0, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " field-customer ")]//*[contains(concat(" ", normalize-space(@class), " "), " mdl-chip ")]'));
        self::assertCount(1, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " field-customer ")]//span[contains(concat(" ", normalize-space(@class), " "), " mdl-chip__contact ")]'));
        self::assertCount(2, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " field-account ")]//div[contains(concat(" ", normalize-space(@class), " "), " tags-box ")]//*[contains(concat(" ", normalize-space(@class), " "), " tag ")]'));
        self::assertCount(1, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-info ")]//button[@id="btn-favorite-77" and @aria-pressed="true"]'));
        self::assertCount(0, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-info ")]//*[@id="accesses-77" and contains(concat(" ", normalize-space(@class), " "), " sp-status-badge ")]'));
        self::assertGreaterThan(0, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-actions ")]//button[@type="button" and contains(concat(" ", normalize-space(@class), " "), " btn-action ") and contains(concat(" ", normalize-space(@class), " "), " sp-row-action-btn ")]')->count());
        self::assertCount(0, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-actions ")]//button[contains(concat(" ", normalize-space(@class), " "), " sp-row-action-btn ") and contains(concat(" ", normalize-space(@class), " "), " mdl-button ")]'));
        self::assertCount(1, $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-actions ")]//button[contains(concat(" ", normalize-space(@class), " "), " mdl-button ")]'));
        self::assertSame(
            '0',
            $row->filterXPath('.//div[contains(concat(" ", normalize-space(@class), " "), " account-actions ")]//button[contains(concat(" ", normalize-space(@class), " "), " sp-row-action-btn ")]')->first()->attr('data-parent-id')
        );
    }

    #[Test]
    public function searchHeaderSingleSortControlAndDirectionSemantics(): void
    {
        $account = AccountDataGenerator::factory()->buildAccountSearchView();

        $runSort = function (int $skey, int $sorder) use ($account): Crawler {
            $this->addDatabaseMapperResolver(
                AccountSearchView::class,
                QueryResult::withTotalNumRows([$account], 1)
            );
            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php', ['r' => 'account/search', 'skey' => $skey, 'sorder' => $sorder]),
                [
                    ThemeIconsInterface::class =>
                        require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
                ]
            );

            ob_start();
            self::runApp($container);
            $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $output['status']);

            return new Crawler($output['data']['html']);
        };

        $ascCrawler = $runSort(1, 0);
        $nameBtnAsc = $ascCrawler->filterXPath('//button[@id="btn-order-1"]');
        $nameHeaderAsc = $ascCrawler->filterXPath('//li[@role="columnheader"][.//button[@id="btn-order-1"]]');
        $clientHeaderAsc = $ascCrawler->filterXPath('//li[@role="columnheader"][.//button[@id="btn-order-5"]]');

        self::assertSame('ascending', $nameHeaderAsc->attr('aria-sort'));
        self::assertStringContainsString('is-sorted', (string)$nameHeaderAsc->attr('class'));
        self::assertStringContainsString('is-sorted', (string)$nameBtnAsc->attr('class'));
        self::assertSame('1', $nameBtnAsc->attr('data-dir'));
        self::assertStringContainsString('Ascending', (string)$nameBtnAsc->attr('aria-label'));
        self::assertSame('arrow_upward', trim($nameBtnAsc->filterXPath('.//i[contains(concat(" ", normalize-space(@class), " "), " sp-sort-label__icon ")]')->text()));
        self::assertSame('none', $clientHeaderAsc->attr('aria-sort'));
        self::assertSame('0', $ascCrawler->filterXPath('//button[@id="btn-order-5"]')->attr('data-dir'));

        $descCrawler = $runSort(1, 1);
        $nameBtnDesc = $descCrawler->filterXPath('//button[@id="btn-order-1"]');
        $nameHeaderDesc = $descCrawler->filterXPath('//li[@role="columnheader"][.//button[@id="btn-order-1"]]');
        self::assertSame('descending', $nameHeaderDesc->attr('aria-sort'));
        self::assertSame('0', $nameBtnDesc->attr('data-dir'));
        self::assertStringContainsString('Descending', (string)$nameBtnDesc->attr('aria-label'));
        self::assertSame('arrow_downward', trim($nameBtnDesc->filterXPath('.//i[contains(concat(" ", normalize-space(@class), " "), " sp-sort-label__icon ")]')->text()));
    }

    #[Test]
    public function searchEmptyStateDistinguishesFilteredVsUnfiltered(): void
    {
        $runEmpty = function (array $params): Crawler {
            $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([], 0));
            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php', array_merge(['r' => 'account/search'], $params)),
                [
                    ThemeIconsInterface::class =>
                        require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
                ]
            );

            ob_start();
            self::runApp($container);
            $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('OK', $output['status']);

            return new Crawler($output['data']['html']);
        };

        $unfiltered = $runEmpty([]);
        self::assertCount(1, $unfiltered->filterXPath('//div[contains(concat(" ", normalize-space(@class), " "), " sp-search-empty ")]'));
        self::assertStringContainsString('No records found', $unfiltered->text());
        self::assertStringContainsString('Showing 0 accounts', $unfiltered->text());
        self::assertCount(0, $unfiltered->filterXPath('//button[contains(concat(" ", normalize-space(@class), " "), " sp-empty-reset ")]'));

        $filtered = $runEmpty(['search' => 'nonexistent']);
        self::assertCount(1, $filtered->filterXPath('//div[contains(concat(" ", normalize-space(@class), " "), " sp-search-empty ")]'));
        self::assertStringContainsString('No matching accounts found', $filtered->text());
        self::assertStringContainsString('Showing 0 accounts', $filtered->text());
        $reset = $filtered->filterXPath('//button[@type="button" and contains(concat(" ", normalize-space(@class), " "), " sp-empty-reset ")]');
        self::assertCount(1, $reset);
        self::assertStringContainsString('Clear filters', $reset->text());
    }

    #[Test]
    #[DataProvider('wikiSearchCases')]
    public function searchWikiLinkDoesNotOfferEmbeddedView(bool $legacyEnabled, string $name, bool $matches): void
    {
        $this->legacyWikiEnabled = $legacyEnabled;
        $generated = AccountDataGenerator::factory()->buildAccountSearchView();
        $account = new AccountSearchView(array_merge($generated->toArray(null, null, true), [
            'name' => $name,
            'clientName' => 'équipe Démo',
        ]));
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));
        $permission = new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH);
        $permission->setResultView(true);
        $permission->setShowView(true);
        $acl = self::createStub(AccountAclService::class);
        $acl->method('getForSearch')->willReturn([(int)$account->getId() => $permission]);
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'account/search']),
            [AccountAclService::class => $acl]
        );

        ob_start();
        self::runApp($container);
        $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR)['data']['html'];

        $chip = (new Crawler($output))->filterXPath(
            '//span[contains(concat(" ", normalize-space(@class), " "), " mdl-chip__contact ")]'
        );
        self::assertSame('É', $chip->text());
        self::assertStringNotContainsString('data-onclick="wiki/show"', $output);
        if ($matches) {
            self::assertStringContainsString('https://wiki.example.test/page/Wiki+Account', $output);
        } else {
            self::assertStringNotContainsString('https://wiki.example.test/page/', $output);
        }
    }

    #[Test]
    public function searchClientWikiLinkEncodesClientNameAndHardensAnchor(): void
    {
        $this->legacyWikiEnabled = false;
        $this->wikiSearchUrl = 'https://wiki.example.test/search?q=';

        $generated = AccountDataGenerator::factory()->buildAccountSearchView();
        $account = new AccountSearchView(array_merge($generated->toArray(null, null, true), [
            'id' => 88,
            'name' => 'Portal',
            'clientName' => 'Acme "Prod" & Co',
        ]));
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $permission = new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH);
        $permission->setResultView(true);
        $permission->setShowView(true);
        $acl = self::createStub(AccountAclService::class);
        $acl->method('getForSearch')->willReturn([88 => $permission]);

        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'account/search']),
            [AccountAclService::class => $acl]
        );

        ob_start();
        self::runApp($container);
        $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR)['data']['html'];

        $clientLink = (new Crawler($output))->filterXPath(
            '//div[@id="search-rows"]//a[contains(concat(" ", normalize-space(@class), " "), " sp-client-link ")]'
        );
        self::assertCount(1, $clientLink);
        self::assertSame('https://wiki.example.test/search?q=Acme+%22Prod%22+%26+Co', $clientLink->attr('href'));
        self::assertSame('_blank', $clientLink->attr('target'));
        self::assertSame('noopener noreferrer', $clientLink->attr('rel'));
    }

    #[Test]
    public function searchRowsRenderKeyboardFocusableAccountTitleButtonWhenAccountLinkEnabled(): void
    {
        $this->accountLink = true;
        $this->optionalActions = true;

        $generated = AccountDataGenerator::factory()->buildAccountSearchView();
        $account = new AccountSearchView(array_merge($generated->toArray(null, null, true), [
            'id' => 91,
            'name' => 'Vault <Primary>',
            'clientName' => 'Client Co',
            'categoryName' => 'SSH',
            'parentId' => 0,
        ]));
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $permission = new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH);
        $permission->setResultView(true);
        $permission->setShowView(true);
        $permission->setShowEdit(true);
        $acl = self::createStub(AccountAclService::class);
        $acl->method('getForSearch')->willReturn([91 => $permission]);

        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'account/search']),
            [
                AccountAclService::class => $acl,
                ThemeIconsInterface::class =>
                    require REAL_APP_ROOT . '/app/modules/web/themes/material-blue/inc/Icons.php',
            ]
        );

        ob_start();
        self::runApp($container);
        $output = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR)['data']['html'];

        $crawler = new Crawler($output);
        $titleBtn = $crawler->filterXPath(
            '//div[@id="search-rows"]//button[@type="button" and @data-onclick="account/view" and contains(concat(" ", normalize-space(@class), " "), " sp-account-title ")]'
        );
        self::assertCount(1, $titleBtn);
        self::assertSame('91', $titleBtn->attr('data-item-id'));
        self::assertSame('Vault <Primary>', trim($titleBtn->text()));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveRequest()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveRequest/100'],
                ['description' => self::$faker->text()]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Request done","data":{"itemId":100,"nextAction":"1"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEditRestore()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $historyId = self::$faker->randomNumber(3);
        $accountId = self::$faker->randomNumber(3);

        $history = $accountDataGenerator->buildAccountHistoryData()->mutate([
            'id' => $historyId,
            'accountId' => $accountId,
            'parentId' => 0,
        ]);

        $this->addDatabaseMapperResolver(
            AccountHistory::class,
            new QueryResult([$history])
        );

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()->mutate(['id' => $accountId, 'parentId' => 0])])
        );

        $this->addDatabaseMapperResolver(
            Client::class,
            new QueryResult([ClientGenerator::factory()->buildClient()->mutate(['id' => $history->getClientId()])])
        );

        $this->addDatabaseMapperResolver(
            Category::class,
            new QueryResult([CategoryGenerator::factory()->buildCategory()->mutate(['id' => $history->getCategoryId()])])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => sprintf("account/saveEditRestore/%d/%d", $historyId, $accountId)],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account restored","data":{"itemId":'
            . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEditPass()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
        ];

        $accountId = self::$faker->randomNumber(3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveEditPass/' . $accountId],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Password updated","data":{"itemId":' . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEdit()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $existingAccount = $accountDataGenerator->buildAccount()->mutate([
            'isPrivate' => 0,
            'isPrivateGroup' => 0,
        ]);

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$existingAccount])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount()->mutate(['parentId' => 0]);

        $this->addDatabaseMapperResolver(
            \SP\Domain\Client\Models\Client::class,
            new QueryResult([new \SP\Domain\Client\Models\Client(['id' => $account->getClientId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\Category\Models\Category::class,
            new QueryResult([new \SP\Domain\Category\Models\Category(['id' => $account->getCategoryId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\User::class,
            new QueryResult([
                new \SP\Domain\User\Models\User([
                    'id' => $existingAccount->getUserId(),
                    'userGroupId' => $existingAccount->getUserGroupId(),
                ]),
            ])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\UserGroup::class,
            new QueryResult([new \SP\Domain\User\Models\UserGroup(['id' => $existingAccount->getUserGroupId()])])
        );

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => 0,
            'private_group_enabled' => 0,
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $accountId = self::$faker->randomNumber(3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveEdit/' . $accountId],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account updated","data":{"itemId":' . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveDelete()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveDelete/1'])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account removed","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCopy')]
    public function copy()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copy/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function copyFormRejectsMissingSourceAccount(): void
    {
        $sourceId = 42;
        $accountRepository = $this->createMock(AccountRepository::class);
        $accountRepository->expects(self::once())
            ->method('getByIdEnriched')
            ->with($sourceId)
            ->willReturn(new QueryResult([]));

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/copy/' . $sourceId, 'isAjax' => '1']),
            [AccountRepository::class => $accountRepository]
        );
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(500, $response->code());
        self::assertSame("The account doesn't exist", $response->body());
        $this->expectOutputString($response->body());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function copyPass()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )->mutate(['parentId' => 0])
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copyPass/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Password copied","data":{"accpass":"some_data"}}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function copyPassHistory()
    {
        $accountGenerator = AccountDataGenerator::factory();
        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountGenerator->buildAccount()->mutate(['id' => 1, 'parentId' => 0])])
        );
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    $accountGenerator->buildAccountDataView()
                                )->mutate(['accountId' => 1, 'parentId' => 0])
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copyPassHistory/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Password copied","data":{"accpass":"some_data"}}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCreate')]
    public function create()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/create'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerAccountContentPage')]
    public function viewDirectPageUsesAccountContentView(): void
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()->mutate(['parentId' => 0])])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/view/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCreateAccountContentPage')]
    public function createDirectPageUsesAccountContentView(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/create'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerAccountContentPage')]
    public function editDirectPageUsesAccountContentView(): void
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()->mutate(['parentId' => 0])])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/edit/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDelete')]
    public function delete()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()->mutate(['parentId' => 0])])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/delete/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerEdit')]
    public function edit()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()->mutate(['parentId' => 0])])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/edit/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerRequestAccess')]
    public function requestAccess()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/requestAccess/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);

        self::assertSame(200, $container->get(\Klein\Response::class)->code());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCopy()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount()->mutate(['parentId' => 0]);

        $this->addDatabaseMapperResolver(
            \SP\Domain\Client\Models\Client::class,
            new QueryResult([new \SP\Domain\Client\Models\Client(['id' => $account->getClientId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\Category\Models\Category::class,
            new QueryResult([new \SP\Domain\Category\Models\Category(['id' => $account->getCategoryId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\User::class,
            new QueryResult([
                new \SP\Domain\User\Models\User([
                    'id' => $account->getUserId(),
                    'userGroupId' => $account->getUserGroupId(),
                ]),
            ])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\UserGroup::class,
            new QueryResult([new \SP\Domain\User\Models\UserGroup(['id' => $account->getUserGroupId()])])
        );

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => 0,
            'private_group_enabled' => 0,
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveCopy'], $paramsPost)
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account created","data":{"itemId":100,"nextAction":"5"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCreate()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount()->mutate(['parentId' => 0]);

        $this->addDatabaseMapperResolver(
            \SP\Domain\Client\Models\Client::class,
            new QueryResult([new \SP\Domain\Client\Models\Client(['id' => $account->getClientId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\Category\Models\Category::class,
            new QueryResult([new \SP\Domain\Category\Models\Category(['id' => $account->getCategoryId()])])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\User::class,
            new QueryResult([
                new \SP\Domain\User\Models\User([
                    'id' => $account->getUserId(),
                    'userGroupId' => $account->getUserGroupId(),
                ]),
            ])
        );
        $this->addDatabaseMapperResolver(
            \SP\Domain\User\Models\UserGroup::class,
            new QueryResult([new \SP\Domain\User\Models\UserGroup(['id' => $account->getUserGroupId()])])
        );

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => 0,
            'private_group_enabled' => 0,
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveCreate'], $paramsPost)
        );

        IntegrationTestCase::runApp($container);

        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        $this->expectOutputString(
            '{"status":"OK","description":"Account created","data":{"itemId":100,"nextAction":"5"}}'
        );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCopy(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewPassHistory(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup" and @class="box-password-view"]//table//td[starts-with(@class,"dialog-text")]|//button'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertFalse($json->data->useimage);
        self::assertEquals('OK', $json->status);
        self::assertStringNotContainsString('mdl-color-text--amber-A200', $json->data->html);
        self::assertStringNotContainsString('mdl-color-text--amber-A100', $json->data->html);
        self::assertStringNotContainsString('mdl-color--amber-A200', $json->data->html);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewPass(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup" and @class="box-password-view"]//table//td[starts-with(@class,"dialog-text")]|//button'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertFalse($json->data->useimage);
        self::assertEquals('OK', $json->status);
        self::assertStringNotContainsString('mdl-color-text--amber-A200', $json->data->html);
        self::assertStringNotContainsString('mdl-color-text--amber-A100', $json->data->html);
        self::assertStringNotContainsString('mdl-color--amber-A200', $json->data->html);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewLink(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@id="actions" and @class="public-link"]//table[@class="data"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
        self::assertCount(1, $crawler->filterXPath('//button[@id="btnClipPass" and contains(@class, "sp-btn-primary") and @aria-label]'));
        self::assertCount(1, $crawler->filterXPath('//input[@id="password" and contains(concat(" ", normalize-space(@class), " "), " passwordfield__no-pki ")]'));
        self::assertCount(1, $crawler->filterXPath('//input[@id="password" and @type="password" and contains(concat(" ", normalize-space(@class), " "), " passwordfield__input-show ")]'));
        self::assertStringNotContainsString('mdl-color--indigo-A200', $output);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewLinkEscapedPassword(string $output): void
    {
        self::assertStringNotContainsString('<script>alert(1)</script>', $output);
        self::assertStringContainsString(
            '&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;',
            $output
        );

        $crawler = new Crawler($output);
        $password = $crawler->filterXPath('//input[@id="password"]');

        self::assertCount(1, $password);
        self::assertSame('"><script>alert(1)</script>', $password->attr('value'));
        self::assertCount(0, $crawler->filterXPath('//script[contains(text(),"alert(1)")]'));
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewLinkError(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath('//ul[contains(@class,"errors")]/li[contains(@class,"msg-warning")]');

        self::assertCount(1, $filter);
    }

    /**
     * @return SessionContext
     * @throws Exception
     * @throws \SP\Domain\Core\Exceptions\SPException
     */
    private function getUnauthenticatedContext(bool $loggedIn = false): SessionContext
    {
        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn($loggedIn);
        $context->method('getAuthCompleted')->willReturn(false);
        $context->method('getUserData')->willReturn($this->getUserDataDto());
        $context->method('getUserProfile')->willReturn($this->getUserProfile());

        return $context;
    }

    /**
     * @return DatabaseUtilInterface
     * @throws Exception
     */
    private function databaseUtilStub(): DatabaseUtilInterface
    {
        $databaseUtil = $this->createStub(DatabaseUtilInterface::class);
        $databaseUtil->method('checkDatabaseConnection')->willReturn(true);
        $databaseUtil->method('checkDatabaseTables')->willReturn(true);

        return $databaseUtil;
    }

    /**
     * @param string $payload
     * @return PublicLink
     */
    private function buildPublicLinkWithPayload(string $payload): PublicLink
    {
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        return PublicLinkDataGenerator::factory()
                                      ->buildPublicLink()
                                      ->mutate(
                                          [
                                              'dateExpire' => time() + 100,
                                              'maxCountViews' => 3,
                                              'countViews' => 0,
                                              'hash' => $publicLinkKey->getHash(),
                                              'data' => $payload
                                          ]
                                      );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewHistory(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerView(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
        self::assertStringNotContainsString('mdl-color--indigo-A200', $output);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerSearch(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath('//div[@id="res-content"]/div')->extract(['id']);

        self::assertCount(4, $filter);
        self::assertEquals('OK', $json->status);
        self::assertStringNotContainsString('mdl-color-text--amber-A200', $json->data->html);
        self::assertStringNotContainsString('mdl-color-text--amber-A100', $json->data->html);
        self::assertStringNotContainsString('mdl-color--amber-A200', $json->data->html);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerRequestAccess(string $output): void
    {
        $crawler = new Crawler($output);
        $form = $crawler->filterXPath(
            '//form[@id="frmRequestModify" and @name="requestmodify" and @method="post"'
            . ' and @data-action-route="account/saveRequest" and @data-onsubmit="account/request"]'
        );

        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath('.//textarea[@name="description"]'));
        self::assertCount(1, $crawler->filterXPath('//button[@id="btnSave" and @form="frmRequestModify"]'));
        self::assertCount(1, $crawler->filterXPath('//button[@id="btnBack"]'));
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerDelete(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount" and @data-action-route="account/saveDelete"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
        self::assertStringNotContainsString('mdl-color--indigo-A200', $output);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerEdit(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount" and @data-action-route="account/saveEdit"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerIndex(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@id="searchbox"]/form[@name="frmSearch"]|//div[@id="res-content"]'
        )->extract(['id']);

        self::assertCount(2, $filter);
        self::assertStringNotContainsString('mdl-color--indigo-A200', $output);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCreate(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " data-container ")]//form[@name="frmaccount" and @data-action-route="account/saveCreate"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerAccountContentPage(string $output): void
    {
        $crawler = new Crawler($output);

        self::assertCount(
            1,
            $crawler->filterXPath('//div[@id="content" and @data-page="account"]'),
            'Direct account pages must stamp the account view binder on #content'
        );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCreateAccountContentPage(string $output): void
    {
        $this->outputCheckerAccountContentPage($output);

        $crawler = new Crawler($output);

        self::assertCount(
            1,
            $crawler->filterXPath('//select[@id="parent_account_id" and @data-item-id="0"]'),
            'The blank account create parent select must expose data-item-id="0"'
        );
    }

    #[Test]
    public function editRendersFileDropzoneWhenUploadIsAuthorized(): void
    {
        $output = $this->renderAccountRouteWithFiles('account/edit/100', true);
        $crawler = new Crawler($output);

        self::assertCount(1, $crawler->filterXPath('//div[@id="file-panel"]//div[@id="list-account-files"]'));
        self::assertCount(1, $crawler->filterXPath('//div[@id="file-panel"]//div[@id="box-upload-files"]'));

        $dropzone = $crawler->filterXPath('//div[@id="box-upload-files"]//div[@id="drop-account-files"]');
        self::assertCount(1, $dropzone);
        self::assertSame('accountFile/upload', $dropzone->attr('data-action-route'));
        self::assertSame('100', $dropzone->attr('data-item-id'));
        self::assertSame('TXT,PNG', $dropzone->attr('data-files-ext'));
        self::assertSame('button', $dropzone->attr('role'));
        self::assertSame('0', $dropzone->attr('tabindex'));
        self::assertSame('drop-account-files-label', $dropzone->attr('aria-labelledby'));
        self::assertSame('drop-account-files-hint', $dropzone->attr('aria-describedby'));
        self::assertStringContainsString(
            'Drop files here (max. 5) or click to select',
            $dropzone->filterXPath('.//*[@id="drop-account-files-label"]')->text()
        );
        self::assertStringContainsString(
            'Maximum file size:',
            $dropzone->filterXPath('.//*[@id="drop-account-files-hint"]')->text()
        );
        self::assertCount(
            1,
            $crawler->filterXPath('//div[@id="box-upload-files"]/*[contains(@class, "sp-file-upload-status") and @role="status" and @aria-live="polite"]')
        );
        self::assertCount(0, $crawler->filterXPath('//div[@id="box-upload-files"]//*[contains(@class, "mdl-tooltip")]'));

        self::assertCount(
            1,
            $crawler->filterXPath('//div[@id="box-upload-files"]//form[@id="fileUploadForm"]//input[@id="inFile" and not(@tabindex)]')
        );
    }

    #[Test]
    public function editOmitsFileDropzoneWhenFileUploadActionIsDenied(): void
    {
        $output = $this->renderAccountRouteWithFiles('account/edit/100', false);
        $crawler = new Crawler($output);

        self::assertCount(1, $crawler->filterXPath('//div[@id="file-panel"]//div[@id="list-account-files"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="box-upload-files"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="drop-account-files"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="fileUploadForm"]'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function nonEditAccountRoutesProvider(): array
    {
        return [
            'view' => ['account/view/100', true],
            'delete' => ['account/delete/100', false],
            'editPass' => ['account/editPass/100', false],
        ];
    }

    #[Test]
    #[DataProvider('nonEditAccountRoutesProvider')]
    public function nonEditAccountRoutesOmitFileDropzone(string $route, bool $expectsFileList): void
    {
        $output = $this->renderAccountRouteWithFiles($route, true);
        $crawler = new Crawler($output);

        if ($expectsFileList) {
            self::assertCount(1, $crawler->filterXPath('//div[@id="file-panel"]//div[@id="list-account-files"]'));
        }

        self::assertCount(0, $crawler->filterXPath('//*[@id="box-upload-files"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="drop-account-files"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="fileUploadForm"]'));
    }

    private function renderAccountRouteWithFiles(string $route, bool $allowFileUpload): string
    {
        $this->filesEnabled = true;

        $accountView = AccountDataGenerator::factory()
            ->buildAccountDataView()
            ->mutate(['id' => 100, 'parentId' => 0]);

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountView])
        );
        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult([new Item(['id' => 101, 'name' => 'Linked Item'])])
        );

        $acl = $this->createMock(AclInterface::class);
        $acl->method('checkUserAccess')
            ->willReturnCallback(
                static fn(int $actionId): bool => $actionId !== AclActionsInterface::ACCOUNT_FILE_UPLOAD
                    || $allowFileUpload
            );
        $acl->method('getRouteFor')
            ->willReturnCallback(
                static fn(int $actionId): string => match ($actionId) {
                    AclActionsInterface::ACCOUNT_FILE_LIST => 'accountFile/list',
                    AclActionsInterface::ACCOUNT_FILE_UPLOAD => 'accountFile/upload',
                    default => (string)$actionId,
                }
            );

        $accountAcl = self::createStub(AccountAclService::class);
        $accountAcl->method('getAcl')
            ->willReturnCallback(
                static fn(int $actionId): AccountPermission => (new AccountPermission($actionId))
                    ->setCompiledAccountAccess(true)
                    ->setCompiledShowAccess(true)
                    ->setResultView(true)
                    ->setResultEdit(true)
                    ->setShowFiles($acl->checkUserAccess(AclActionsInterface::ACCOUNT_FILE))
                    ->setShowDelete($acl->checkUserAccess(AclActionsInterface::ACCOUNT_DELETE))
            );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => $route]),
            [
                AclInterface::class => $acl,
                AccountAclService::class => $accountAcl,
            ]
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        return $output;
    }

    #[Test]
    public function editPassRendersModernizedLayoutAndReadOnlyContext(): void
    {
        $this->accountExpireEnabled = true;

        $accountView = AccountDataGenerator::factory()
            ->buildAccountDataView()
            ->mutate([
                'id' => 100,
                'parentId' => 0,
                'name' => 'Production <Gateway> & DB',
                'clientName' => 'Acme "Core"',
                'url' => 'https://portal.example.test/login?next=home&mode=1',
                'login' => 'svc_admin&ops',
                'passDateChange' => 0,
            ]);

        $output = $this->renderAccountEditPass($accountView, false);
        $this->outputCheckerAccountContentPage($output);

        $crawler = new Crawler($output);

        self::assertCount(
            1,
            $crawler->filterXPath(
                '//div[contains(concat(" ", normalize-space(@class), " "), " sp-account-page ")'
                . ' and contains(concat(" ", normalize-space(@class), " "), " sp-account-editpass-page ")]'
            )
        );
        self::assertCount(
            1,
            $crawler->filterXPath(
                '//div[@id="title" and contains(concat(" ", normalize-space(@class), " "), " titleNormal ")]'
            )
        );
        self::assertCount(
            0,
            $crawler->filterXPath(
                '//div[@id="title" and contains(concat(" ", normalize-space(@class), " "), " titleOrange ")]'
            )
        );
        self::assertCount(1, $crawler->filterXPath('//div[@id="title"]//i[@aria-hidden="true"]'));
        self::assertCount(
            1,
            $crawler->filterXPath('//div[@id="title"]/h1[normalize-space(.)="Edit Account Password"]')
        );

        self::assertCount(
            0,
            $crawler->filterXPath('//table[contains(concat(" ", normalize-space(@class), " "), " data ")]')
        );
        self::assertCount(
            0,
            $crawler->filterXPath('//input[@name="name" or @name="client" or @name="url" or @name="login"]')
        );

        $context = $crawler->filterXPath(
            '//section[contains(concat(" ", normalize-space(@class), " "), " sp-account-context ")]'
        );
        self::assertCount(1, $context);
        self::assertStringContainsString('Production &lt;Gateway&gt; &amp; DB', $output);
        self::assertStringContainsString('Acme &quot;Core&quot;', $output);
        self::assertStringContainsString('svc_admin&amp;ops', $output);

        $urlLink = $context->filterXPath(
            './/a[@href="https://portal.example.test/login?next=home&mode=1"'
            . ' and @target="_blank" and @rel="noopener noreferrer"]'
        );
        self::assertCount(1, $urlLink);

        $form = $crawler->filterXPath(
            '//form[@id="frmEditPass" and @data-onsubmit="account/save"'
            . ' and @data-action-route="account/saveEditPass" and @data-item-id="100" and @data-hash=""]'
        );
        self::assertCount(1, $form);

        $password = $form->filterXPath(
            './/input[@id="password" and @name="password" and @type="password" and @required'
            . ' and @autocomplete="new-password" and @aria-describedby="password-error"]'
        );
        self::assertCount(1, $password);
        self::assertStringContainsString('passwordfield__input', (string)$password->attr('class'));
        self::assertCount(
            1,
            $form->filterXPath(
                './/div[@id="password-error"'
                . ' and contains(concat(" ", normalize-space(@class), " "), " sp-password-required-error ")'
                . ' and @hidden]'
            )
        );

        $repeat = $form->filterXPath(
            './/input[@id="password_repeat" and @name="password_repeat" and @type="password" and @required'
            . ' and @autocomplete="new-password" and @aria-describedby="password-repeat-error"]'
        );
        self::assertCount(1, $repeat);
        self::assertSame('Passwords do not match', $repeat->attr('data-mismatch-msg'));
        self::assertSame('Password (repeat)', trim($form->filterXPath('.//label[@for="password_repeat"]')->text()));
        self::assertCount(
            1,
            $form->filterXPath(
                './/div[@id="password-repeat-error"'
                . ' and contains(concat(" ", normalize-space(@class), " "), " sp-password-match-error ") and @hidden]'
            )
        );

        self::assertCount(
            1,
            $form->filterXPath('.//input[@id="password_date_expire" and @name="password_date_expire" and @type="date"]')
        );
        self::assertCount(
            1,
            $form->filterXPath(
                './/button[@type="button"'
                . ' and contains(concat(" ", normalize-space(@class), " "), " sp-datepicker-trigger ")'
                . ' and @aria-label="Select date"]'
            )
        );

        $back = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " item-actions ")]/ul/li'
            . '/button[@id="btnBack" and @type="button"'
            . ' and contains(concat(" ", normalize-space(@class), " "), " btn-back ")'
            . ' and contains(concat(" ", normalize-space(@class), " "), " mdl-button--fab ")'
            . ' and contains(concat(" ", normalize-space(@class), " "), " mdl-button--mini-fab ")'
            . ' and @aria-label="Back" and @title="Back"]'
        );
        self::assertCount(1, $back);
        self::assertSame('arrow_back', trim($back->filterXPath('.//i[@aria-hidden="true"]')->text()));

        $save = $crawler->filterXPath(
            '//div[contains(concat(" ", normalize-space(@class), " "), " item-actions ")]/ul/li'
            . '/button[@id="btnSave" and @type="submit" and @form="frmEditPass"'
            . ' and contains(concat(" ", normalize-space(@class), " "), " mdl-button--fab ")'
            . ' and contains(concat(" ", normalize-space(@class), " "), " mdl-button--mini-fab ")'
            . ' and @aria-label="Save" and @title="Save"]'
        );
        self::assertCount(1, $save);
        self::assertSame('save', trim($save->filterXPath('.//i[@aria-hidden="true"]')->text()));
    }

    #[Test]
    public function editPassRendersPreEncodedContextValuesWithoutDoubleEscaping(): void
    {
        $accountView = AccountDataGenerator::factory()
            ->buildAccountDataView()
            ->mutate([
                'id' => 100,
                'parentId' => 0,
                'name' => 'Gateway &lt;Prod&gt; &amp; API',
                'url' => 'https://portal.example.test/auth?account=1&amp;env=staging',
                'login' => 'svc&amp;ops',
            ]);

        $output = $this->renderAccountEditPass($accountView, true);
        $crawler = new Crawler($output);

        $context = $crawler->filterXPath(
            '//section[contains(concat(" ", normalize-space(@class), " "), " sp-account-context ")]'
        );
        self::assertCount(1, $context);
        self::assertStringNotContainsString('&amp;amp;', $output);
        self::assertSame('Gateway <Prod> & API', trim($context->filterXPath('.//dd')->eq(0)->text()));
        self::assertSame(
            'https://portal.example.test/auth?account=1&env=staging',
            $context->filterXPath('.//a')->attr('href')
        );
        self::assertSame('svc&ops', trim($context->filterXPath('.//dd')->eq(3)->text()));
    }

    #[Test]
    public function editPassRendersNonHttpUrlAsPlainTextWithoutUnsafeAnchor(): void
    {
        $accountView = AccountDataGenerator::factory()
            ->buildAccountDataView()
            ->mutate([
                'id' => 100,
                'parentId' => 0,
                'url' => 'javascript:alert(1)',
                'login' => '',
            ]);

        $output = $this->renderAccountEditPass($accountView, true);
        $crawler = new Crawler($output);

        $context = $crawler->filterXPath(
            '//section[contains(concat(" ", normalize-space(@class), " "), " sp-account-context ")]'
        );
        self::assertCount(1, $context);
        self::assertCount(0, $context->filterXPath('.//a'));
        self::assertStringContainsString('javascript:alert(1)', $context->text());
    }

    #[Test]
    public function editPassBlocksUnauthorizedAccountAccess(): void
    {
        $accountView = AccountDataGenerator::factory()
            ->buildAccountDataView()
            ->mutate(['id' => 100, 'parentId' => 0]);

        $this->addDatabaseMapperResolver(AccountView::class, new QueryResult([$accountView]));

        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);
        $acl->method('getRouteFor')->willReturnCallback(static fn(int $actionId): string => (string)$actionId);

        $accountAcl = self::createStub(AccountAclService::class);
        $accountAcl->method('getAcl')
            ->willReturn((new AccountPermission(AclActionsInterface::ACCOUNT_EDIT_PASS))
                ->setCompiledAccountAccess(false)
                ->setCompiledShowAccess(false));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/editPass/100', 'isAjax' => 1]),
            [
                AclInterface::class => $acl,
                AccountAclService::class => $accountAcl,
            ]
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        self::assertStringNotContainsString('id="frmEditPass"', $output);
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function editPassRequiresCompletedSession(bool $loggedIn): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('getByIdEnriched');

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/editPass/100', 'isAjax' => '1']),
            [
                Context::class => $this->getUnauthenticatedContext($loggedIn),
                AccountService::class => $accountService,
            ]
        );

        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        $this->expectOutputString('<script>sysPassApp.actions.main.logout();</script>');
    }

    #[Test]
    #[TestWith([true, true, true, 200], 'owner with password-edit permission')]
    #[TestWith([true, false, true, 403], 'owner without password-edit permission')]
    #[TestWith([false, true, true, 403], 'peer with password-edit permission')]
    #[TestWith([true, true, false, 500], 'missing account')]
    public function editPassReturnsTheResponseForTheSessionAndAccount(
        bool $ownsAccount,
        bool $canEditPassword,
        bool $accountExists,
        int $expectedStatus
    ): void {
        $user = $this->getUserDataDto()->mutate(['id' => 7]);
        $profile = (new ProfileData())->setAccView(true)->setAccEditPass($canEditPassword);
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $user,
            'getUserProfile' => $profile,
        ]);
        $name = 'Synthetic Edit Password Target';
        $accountView = AccountDataGenerator::factory()->buildAccountDataView()->mutate([
            'id' => 100,
            'parentId' => 0,
            'name' => $name,
            'userId' => $ownsAccount ? $user->id : 8,
            'isPrivate' => 1,
            'isPrivateGroup' => 0,
        ]);
        $this->addDatabaseMapperResolver(AccountView::class, new QueryResult($accountExists ? [$accountView] : []));

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/editPass/100', 'isAjax' => '1']),
            [
                Context::class => $context,
                AclInterface::class => autowire(Acl::class)
                    ->constructorParameter('actions', get(ActionsInterface::class)),
                AccountAclService::class => autowire(AccountAcl::class)
                    ->constructorParameter('fileCache', null),
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame($expectedStatus, $response->code());
        self::assertSame($output, $response->body());
        $crawler = new Crawler($output);
        if ($expectedStatus === 200) {
            self::assertStringContainsString($name, $output);
            $form = $crawler->filterXPath(
                '//form[@id="frmEditPass" and @data-action-route="account/saveEditPass" and @data-item-id="100"]'
            );
            self::assertCount(1, $form);
            self::assertCount(1, $form->filterXPath('.//input[@type="password" and @name="password"]'));
            self::assertCount(1, $form->filterXPath('.//input[@type="password" and @name="password_repeat"]'));
            return;
        }

        if ($expectedStatus === 403) {
            self::assertSame('1', $response->headers()->get('X-SysPass-Access-Denied'));
            self::assertCount(1, $crawler->filterXPath('//*[@id="access-denied-title"]'));
        } else {
            self::assertSame("The account doesn't exist", $output);
        }

        self::assertCount(0, $crawler->filterXPath('//*[@id="frmEditPass"]'));
        self::assertStringNotContainsString($name, $output);
    }

    private function renderAccountEditPass(AccountView $accountView, bool $isAjax): string
    {
        $this->addDatabaseMapperResolver(AccountView::class, new QueryResult([$accountView]));

        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);
        $acl->method('getRouteFor')->willReturnCallback(static fn(int $actionId): string => (string)$actionId);

        $accountAcl = self::createStub(AccountAclService::class);
        $accountAcl->method('getAcl')
            ->willReturn((new AccountPermission(AclActionsInterface::ACCOUNT_EDIT_PASS))
                ->setCompiledAccountAccess(true)
                ->setCompiledShowAccess(true)
                ->setResultView(true)
                ->setResultEdit(true));

        $params = ['r' => 'account/editPass/100'];
        if ($isAjax) {
            $params['isAjax'] = 1;
        }

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', $params),
            [
                AclInterface::class => $acl,
                AccountAclService::class => $accountAcl,
            ]
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        return $output;
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function createRequiresCompletedSession(bool $loggedIn): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/create', 'isAjax' => '1']),
            [Context::class => $this->getUnauthenticatedContext($loggedIn)]
        );

        self::runApp($container);

        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        $this->expectOutputString('<script>sysPassApp.actions.main.logout();</script>');
    }

    #[Test]
    #[TestWith([true, true], 'AJAX with account-create permission')]
    #[TestWith([false, true], 'AJAX without account-create permission')]
    #[TestWith([true, false], 'direct page with account-create permission')]
    #[TestWith([false, false], 'direct page without account-create permission')]
    public function createEnforcesProfilePermission(bool $canCreate, bool $isAjax): void
    {
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => (new ProfileData())->setAccAdd($canCreate),
        ]);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/create', 'isAjax' => (int)$isAjax]),
            [
                Context::class => $context,
                AclInterface::class => autowire(Acl::class)
                    ->constructorParameter('actions', get(ActionsInterface::class)),
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame($canCreate ? 200 : 403, $response->code());
        $crawler = new Crawler($output);
        self::assertCount(
            $canCreate ? 1 : 0,
            $crawler->filterXPath('//form[@name="frmaccount" and @data-action-route="account/saveCreate"]')
        );
        if (!$canCreate) {
            self::assertSame('1', $response->headers()->get('X-SysPass-Access-Denied'));
            self::assertCount(1, $crawler->filterXPath('//*[@id="access-denied-title"]'));
        }
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function editRequiresCompletedSession(bool $loggedIn): void
    {
        $this->assertAccountReadRequiresCompletedSession('account/edit/100', $loggedIn);
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function viewRequiresCompletedSession(bool $loggedIn): void
    {
        $this->assertAccountReadRequiresCompletedSession('account/view/100', $loggedIn);
    }

    private function assertAccountReadRequiresCompletedSession(string $route, bool $loggedIn): void
    {
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects(self::never())->method('getByIdEnriched');

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => $route, 'isAjax' => '1']),
            [
                Context::class => $this->getUnauthenticatedContext($loggedIn),
                AccountService::class => $accountService,
            ]
        );

        self::runApp($container);

        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        $this->expectOutputString('<script>sysPassApp.actions.main.logout();</script>');
    }

    #[Test]
    #[TestWith([true, true, true, 200], 'owner with edit permission')]
    #[TestWith([true, false, true, 403], 'owner without edit permission')]
    #[TestWith([false, true, true, 403], 'peer with edit permission')]
    #[TestWith([true, true, false, 500], 'missing account')]
    public function editReturnsTheResponseForTheSessionAndAccount(
        bool $ownsAccount,
        bool $canEdit,
        bool $accountExists,
        int $expectedStatus
    ): void {
        $this->assertAccountReadResponse('edit', $ownsAccount, $canEdit, $accountExists, $expectedStatus);
    }

    #[Test]
    #[TestWith([true, true, true, 200], 'owner with view permission')]
    #[TestWith([true, false, true, 403], 'owner without view permission')]
    #[TestWith([false, true, true, 403], 'peer with view permission')]
    #[TestWith([true, true, false, 500], 'missing account')]
    public function viewReturnsTheResponseForTheSessionAndAccount(
        bool $ownsAccount,
        bool $canView,
        bool $accountExists,
        int $expectedStatus
    ): void {
        $this->assertAccountReadResponse('view', $ownsAccount, $canView, $accountExists, $expectedStatus);
    }

    private function assertAccountReadResponse(
        string $action,
        bool $ownsAccount,
        bool $hasPermission,
        bool $accountExists,
        int $expectedStatus
    ): void {
        $user = $this->getUserDataDto()->mutate(['id' => 7]);
        $profile = (new ProfileData())
            ->setAccView($action === 'edit' || $hasPermission)
            ->setAccEdit($action === 'edit' && $hasPermission);
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $user,
            'getUserProfile' => $profile,
        ]);
        $name = 'Synthetic Account Target';
        $accountView = AccountDataGenerator::factory()->buildAccountDataView()->mutate([
            'id' => 100,
            'parentId' => 0,
            'name' => $name,
            'userId' => $ownsAccount ? $user->id : 8,
            'isPrivate' => 1,
            'isPrivateGroup' => 0,
        ]);
        $this->addDatabaseMapperResolver(AccountView::class, new QueryResult($accountExists ? [$accountView] : []));

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/' . $action . '/100', 'isAjax' => '1']),
            [
                Context::class => $context,
                AclInterface::class => autowire(Acl::class)
                    ->constructorParameter('actions', get(ActionsInterface::class)),
                AccountAclService::class => autowire(AccountAcl::class)
                    ->constructorParameter('fileCache', null),
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame($expectedStatus, $response->code());
        self::assertSame($output, $response->body());
        $crawler = new Crawler($output);
        if ($expectedStatus === 200) {
            if ($action === 'view') {
                $nameField = $crawler->filterXPath('//form[@id="frmAccount"]//input[@name="name" and @readonly]');
                self::assertCount(1, $nameField);
                self::assertSame($name, $nameField->attr('value'));
                return;
            }

            $form = $crawler->filterXPath(
                '//form[@id="frmAccount" and @data-onsubmit="account/save"'
                . ' and @data-action-route="account/saveEdit" and @data-item-id="100"]'
            );
            self::assertCount(1, $form);
            self::assertSame($name, $form->filterXPath('.//input[@name="name"]')->attr('value'));
            return;
        }

        if ($expectedStatus === 403) {
            self::assertSame('1', $response->headers()->get('X-SysPass-Access-Denied'));
            self::assertCount(1, $crawler->filterXPath('//*[@id="access-denied-title"]'));
        } else {
            self::assertSame("The account doesn't exist", $output);
        }

        self::assertCount(0, $crawler->filterXPath('//*[@id="frmAccount"]'));
        self::assertStringNotContainsString($name, $output);
    }

    #[Test]
    public function getSearchReturnsTheRenderedAccountResult(): void
    {
        $name = 'Synthetic Search Result';
        $account = AccountDataGenerator::factory()->buildAccountSearchView()->mutate(['name' => $name]);
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $container = $this->buildContainer(self::buildRequest('get', 'index.php', [
            'r' => 'account/search',
            'search' => $name,
        ]));

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame($output, $response->body());
        $json = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status']);
        $result = (new Crawler($json['data']['html']))->filterXPath(
            '//*[@id="search-rows"]//*[contains(concat(" ", normalize-space(@class), " "), " sp-account-title ")]'
        );
        self::assertCount(1, $result);
        self::assertSame($name, $result->text());
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete authentication')]
    public function getIndexRequiresCompletedSession(bool $loggedIn): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/index', 'isAjax' => '1']),
            [Context::class => $this->getUnauthenticatedContext($loggedIn)]
        );

        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        $logout = '<script>sysPassApp.actions.main.logout();</script>';
        self::assertSame(200, $response->code());
        self::assertSame($logout, $response->body());
        $this->expectOutputString($logout);
    }

    #[Test]
    public function getIndexReturnsAccountSearchMarkup(): void
    {
        $name = 'Synthetic Account Index Result';
        $account = AccountDataGenerator::factory()->buildAccountSearchView()->mutate(['name' => $name]);
        $this->addDatabaseMapperResolver(AccountSearchView::class, QueryResult::withTotalNumRows([$account], 1));

        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'account/index', 'isAjax' => '1']),
            [
                AclInterface::class => autowire(Acl::class)
                    ->constructorParameter('actions', get(ActionsInterface::class)),
            ]
        );
        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        $body = $response->body();
        $this->expectOutputString($body);
        self::assertSame(200, $response->code());

        $crawler = new Crawler($body);
        self::assertCount(1, $crawler->filterXPath(
            '//div[@id="searchbox"]/form[@id="frmSearch" and @data-onsubmit="account/search" and @data-action-route="account/search"]'
        ));
        $result = $crawler->filterXPath(
            '//*[@id="res-content"]//*[@id="search-rows"]//*[contains(concat(" ", normalize-space(@class), " "), " sp-account-title ")]'
        );
        self::assertCount(1, $result);
        self::assertSame($name, $result->text());
    }
}
