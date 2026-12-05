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

namespace SP\Tests\Modules\Web\Controllers\AccountHistoryManager;

use Klein\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Account\Models\Account;
use SP\Domain\Account\Models\AccountHistory;
use SP\Domain\Account\Ports\AccountHistoryService;
use SP\Domain\Category\Models\Category;
use SP\Domain\Client\Models\Client;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Config\Models\Config;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\AccountDataGenerator;
use SP\Tests\Generators\CategoryGenerator;
use SP\Tests\Generators\ClientGenerator;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\Generators\UserGroupGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class AccountHistoryManagerTest
 */
#[Group('integration')]
class AccountHistoryManagerTest extends IntegrationTestCase
{
    protected function getUserDataDto(): UserDto
    {
        return parent::getUserDataDto()->mutate([
            'id' => 1,
            'userGroupId' => 1,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            $statement = $queryData->getQuery()->getStatement();

            if (str_contains($statement, "SELECT\n    `Account`.`id`\nFROM\n    `Account`")) {
                return new QueryResult([new Simple(['id' => 1])]);
            }

            return $this->resolveDatabaseQuery($queryData);
        };
    }
    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteSingle()
    {
        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([
                AccountDataGenerator::factory()->buildAccount()->mutate([
                    'id' => 1,
                    'userId' => 1,
                    'userGroupId' => 1,
                    'isPrivate' => 0,
                    'isPrivateGroup' => 0,
                ]),
            ])
        );
        $this->addDatabaseMapperResolver(
            AccountHistory::class,
            new QueryResult([
                AccountDataGenerator::factory()->buildAccountHistoryData()->mutate(['id' => 100, 'accountId' => 1]),
            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountHistoryManager/delete/100'])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Account removed","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteMultiple()
    {
        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            $statement = $queryData->getQuery()->getStatement();

            if (str_starts_with($statement, 'DELETE FROM `AccountHistory`')) {
                return new QueryResult([], 3);
            }

            return $this->resolveDatabaseQuery($queryData);
        };

        $generator = AccountDataGenerator::factory();
        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([
                $generator->buildAccount()->mutate([
                    'id' => 1,
                    'userId' => 1,
                    'userGroupId' => 1,
                    'isPrivate' => 0,
                    'isPrivateGroup' => 0,
                ]),
            ])
        );
        $this->addDatabaseMapperResolver(
            AccountHistory::class,
            new QueryResult([
                $generator->buildAccountHistoryData()->mutate(['id' => 100, 'accountId' => 1]),
                $generator->buildAccountHistoryData()->mutate(['id' => 200, 'accountId' => 1]),
                $generator->buildAccountHistoryData()->mutate(['id' => 300, 'accountId' => 1]),
            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'accountHistoryManager/delete'],
                ['items' => [100, 200, 300]]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Accounts removed","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function restoreModified()
    {
        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            $statement = $queryData->getQuery()->getStatement();

            if (str_contains($statement, "SELECT\n    `Account`.`id`\nFROM\n    `Account`")) {
                return new QueryResult([new Simple(['id' => 1])]);
            }

            if (str_contains($statement, '`Client`.`id` = :eligibleClientId')) {
                return new QueryResult([ClientGenerator::factory()->buildClient()]);
            }

            /** @noinspection SqlWithoutWhere */
            if (str_starts_with($statement, 'UPDATE `Account`')) {
                return new QueryResult([], 1);
            }

            if ($queryData->getMapClassName() === AccountHistory::class) {
                $accountHistory = AccountDataGenerator::factory()
                                                      ->buildAccountHistoryData()
                                                      ->mutate(
                                                          [
                                                              'isModify' => 1,
                                                              'isDeleted' => 0,
                                                              'parentId' => 0,
                                                              'clientId' => 1,
                                                              'categoryId' => 1,
                                                          ]
                                                      );

                return new QueryResult([$accountHistory]);
            } elseif ($queryData->getMapClassName() === Account::class) {
                $account = AccountDataGenerator::factory()
                                               ->buildAccount()
                                               ->mutate(['parentId' => 0]);

                return new QueryResult([$account]);
            } elseif ($queryData->getMapClassName() === Client::class) {
                return new QueryResult([ClientGenerator::factory()->buildClient()]);
            } elseif ($queryData->getMapClassName() === Category::class) {
                return new QueryResult([CategoryGenerator::factory()->buildCategory()]);
            } elseif ($queryData->getMapClassName() === Config::class) {
                return new QueryResult([new Config(['parameter' => 'masterPwd', 'value' => 'a_pass'])]);
            }

            return new QueryResult([], 1, 100);
        };

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountHistoryManager/restore/100'])
        );

        IntegrationTestCase::runApp($container);

        self::assertSame(200, $container->get(Response::class)->code());
        $this->expectOutputString('{"status":"OK","description":"Account restored","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function restoreDeleted()
    {
        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            $statement = $queryData->getQuery()->getStatement();

            if (str_contains($statement, '`Client`.`id` = :eligibleClientId')) {
                return new QueryResult([ClientGenerator::factory()->buildClient()]);
            }

            /** @noinspection SqlWithoutWhere */
            if (str_starts_with($statement, 'UPDATE `Account`')) {
                return new QueryResult([], 1);
            }

            if ($queryData->getMapClassName() === AccountHistory::class) {
                $accountHistory = AccountDataGenerator::factory()
                                                      ->buildAccountHistoryData()
                                                      ->mutate([
                                                          'id' => 100,
                                                          'accountId' => 1,
                                                          'userId' => 1,
                                                          'userGroupId' => 1,
                                                          'clientId' => 1,
                                                          'categoryId' => 1,
                                                          'isModify' => 0,
                                                          'isDeleted' => 1,
                                                          'isPrivate' => 0,
                                                          'isPrivateGroup' => 0,
                                                          'pass' => 'p',
                                                          'key' => 'k',
                                                          'parentId' => 0,
                                                          'dateAdd' => '2026-01-01 00:00:00',
                                                      ]);

                return new QueryResult([$accountHistory]);
            } elseif ($queryData->getMapClassName() === Account::class) {
                $account = AccountDataGenerator::factory()
                                               ->buildAccount()
                                               ->mutate(['dateAdd' => '2026-05-01 00:00:00']);

                return new QueryResult([$account]);
            } elseif ($queryData->getMapClassName() === Client::class) {
                return new QueryResult([ClientGenerator::factory()->buildClient()]);
            } elseif ($queryData->getMapClassName() === Category::class) {
                return new QueryResult([CategoryGenerator::factory()->buildCategory()]);
            } elseif ($queryData->getMapClassName() === User::class) {
                return new QueryResult([UserDataGenerator::factory()->buildUserData()]);
            } elseif ($queryData->getMapClassName() === UserGroup::class) {
                return new QueryResult([UserGroupGenerator::factory()->buildUserGroupData()]);
            } elseif ($queryData->getMapClassName() === Config::class) {
                return new QueryResult([new Config(['parameter' => 'masterPwd', 'value' => 'a_pass'])]);
            }

            return new QueryResult([], 1, 100);
        };

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountHistoryManager/restore/100'])
        );

        IntegrationTestCase::runApp($container);

        self::assertSame(200, $container->get(Response::class)->code());
        $this->expectOutputString('{"status":"OK","description":"Account restored","data":null}');
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete')]
    public function restoreRejectsMissingOrIncompleteSession(bool $loggedIn): void
    {
        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn($loggedIn);
        $context->method('getAuthCompleted')->willReturn(false);
        $context->method('getUserData')->willReturn($this->getUserDataDto());
        $context->method('getUserProfile')->willReturn($this->getUserProfile());
        $history = $this->createMock(AccountHistoryService::class);
        $history->expects(self::never())->method('getById');

        $request = self::buildRequest(
            'get',
            'index.php',
            ['r' => 'accountHistoryManager/restore/100', 'isAjax' => '1'],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
        $container = $this->buildContainer($request, [
            Context::class => $context,
            AccountHistoryService::class => $history,
        ]);
        self::runApp($container);

        self::assertSame(200, $container->get(Response::class)->code());
        $this->expectOutputString(
            '{"status":10,"description":"Session not started or timed out","data":[],"messages":[]}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function search()
    {
        $row = [
            'clientName' => 'Synthetic Client',
            'categoryName' => 'Synthetic Category',
            'isModify' => 1,
            'isDeleted' => 0,
            'date' => '2026-01-01 00:00:00',
        ];

        $results = [];
        foreach ([100 => 'Synthetic History One', 200 => 'Synthetic History Two'] as $id => $name) {
            $result = new Simple();
            foreach (['id' => $id, 'name' => $name] + $row as $field => $value) {
                $result->{$field} = $value;
            }
            $results[] = $result;
        }
        $this->addDatabaseMapperResolver(Simple::class, QueryResult::withTotalNumRows($results, 2));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountHistoryManager/search'])
        );

        IntegrationTestCase::runApp($container);

        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());
        $this->expectOutputString($response->body());
        $json = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['status', 'description', 'data'], array_keys($json));
        self::assertSame('OK', $json['status']);
        self::assertSame('', $json['description']);
        self::assertSame(['html'], array_keys($json['data']));
        $crawler = new Crawler($json['data']['html']);
        $filter = $crawler->filterXPath(
            '//table/tbody[@id="data-rows-tblAccountsHistory"]//tr[string-length(@data-item-id) > 0]'
        )
                          ->extract(['data-item-id']);

        self::assertSame(['100', '200'], $filter);
    }
}
