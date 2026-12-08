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

namespace SP\Modules\Web\Controllers\Client;

use function DI\autowire;
use function DI\get;

use Klein\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Client\Models\Client;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\ClientGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class ClientTest
 */
#[Group('integration')]
class ClientTest extends IntegrationTestCase
{
    #[Test]
    #[TestWith([false, false, true, false, 10], 'anonymous')]
    #[TestWith([true, false, true, false, 10], 'authentication incomplete')]
    #[TestWith([true, true, false, false, 'ERROR'], 'account creator without client management')]
    #[TestWith([true, true, true, false, 'OK'], 'delegated client manager')]
    #[TestWith([true, true, false, true, 'OK'], 'application administrator')]
    public function createFormEnforcesSessionAndClientManagementPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageClients,
        bool $appAdmin,
        int|string $expectedStatus
    ): void {
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => $loggedIn,
            'getAuthCompleted' => $authCompleted,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminApp' => $appAdmin]),
            'getUserProfile' => (new ProfileData())->setAccAdd(true)->setMgmCustomers($manageClients),
            'getLocale' => 'en_US',
            'getLastActivity' => time(),
            'getSessionTimeout' => 3600,
        ]);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'client/create'], server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ]),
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

        $response = $container->get(Response::class);
        self::assertSame(200, $response->code());
        $body = json_decode((string)$response->body() ?: $output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($expectedStatus, $body['status']);

        if ($expectedStatus === 10) {
            self::assertSame('Session not started or timed out', $body['description']);
            self::assertSame([], $body['data']);
        } elseif ($expectedStatus === 'ERROR') {
            self::assertSame("You don't have permission to do this operation", $body['description']);
            self::assertNull($body['data']);
        } else {
            $html = $body['data']['html'] ?? null;
            self::assertIsString($html);
            self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $body);
            $form = (new Crawler($html))->filterXPath(
                '//form[@id="frmClients" and @method="post" and @data-onsubmit="appMgmt/save"'
                . ' and @data-action-route="client/saveCreate"]'
            );
            self::assertCount(1, $form);
            self::assertCount(1, $form->filterXPath(
                './/input[@name="name" and @type="text" and @required and @value="" and not(@disabled or @readonly)]'
            ));
            self::assertCount(1, $form->filterXPath('.//input[@name="description" and @value=""]'));
            self::assertCount(1, $form->filterXPath('.//input[@name="isglobal" and @type="checkbox" and not(@checked)]'));
        }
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
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/create'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteMultiple()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/delete', 'items' => [100, 200, 300]])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Clients deleted","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteSingle()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/delete/100'])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Client deleted","data":null}');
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
            Client::class,
            new QueryResult([ClientGenerator::factory()->buildClient()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/edit/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveCreate()
    {
        $data = [
            'name' => self::$faker->name(),
            'description' => self::$faker->text(),
            'isglobal' => self::$faker->boolean(),
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'client/saveCreate'], $data)
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Client added","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveEdit()
    {
        $data = [
            'name' => self::$faker->name(),
            'description' => self::$faker->text(),
            'isglobal' => self::$faker->boolean(),
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'client/saveEdit/100'], $data)
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Client updated","data":null}');
        self::assertSame(200, $container->get(Response::class)->code());
    }

    #[Test]
    public function saveEditRejectsMissingClientName(): void
    {
        $container = $this->buildContainer(
            self::buildRequest(
                'post',
                'index.php',
                ['r' => 'client/saveEdit/100'],
                ['name' => '', 'description' => 'Rejected edit'],
                [],
                ['HTTP_ACCEPT' => 'application/json']
            )
        );

        $this->expectOutputString('{"status":"ERROR","description":"A client name needed","data":null}');
        self::runApp($container);
        self::assertSame(400, $container->get(Response::class)->code());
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
        $clientGenerator = ClientGenerator::factory();

        $this->addDatabaseMapperResolver(
            Client::class,
            QueryResult::withTotalNumRows(
                [
                    $clientGenerator->buildClient(),
                    $clientGenerator->buildClient()
                ],
                2
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/search', 'search' => 'test'])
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
            Client::class,
            new QueryResult([ClientGenerator::factory()->buildClient()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'client/view/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCreate(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup"]//form[@name="frmClients"]//select|//input'
        )->extract(['_name']);

        self::assertCount(4, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerEdit(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup"]//form[@name="frmClients"]//select|//input'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertEquals('OK', $json->status);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerSearch(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//table/tbody[@id="data-rows-tblClients"]//tr[string-length(@data-item-id) > 0]'
        )->extract(['data-item-id']);

        self::assertCount(2, $filter);
        self::assertEquals('OK', $json->status);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerView(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup"]//form[@name="frmClients"]//select|//input'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertEquals('OK', $json->status);
    }
}
