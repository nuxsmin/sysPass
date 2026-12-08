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

namespace SP\Modules\Web\Controllers\UserGroup;

use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Ports\UserGroupRepository;
use SP\Domain\User\Ports\UserService;
use SP\Domain\User\Ports\UserToUserGroupService;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\UserGroupGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;
use function DI\get;

/**
 * Characterisation tests for the UserGroup web area.
 */
#[Group('integration')]
class UserGroupTest extends IntegrationTestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerForm')]
    public function create()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userGroup/create'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDeleteMultiple')]
    public function deleteMultiple()
    {
        $this->databaseQueryResolver = fn($queryData) => new QueryResult(null, 3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'userGroup/delete', 'items' => [100, 200, 300]]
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
    #[BodyChecker('outputCheckerDeleteSingle')]
    public function deleteSingle()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userGroup/delete/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function editRendersRequestedGroupAndMembership(): void
    {
        $group = new UserGroup(['id' => 100, 'name' => 'Synthetic group', 'description' => 'Fixture description']);
        $groups = $this->createMock(UserGroupRepository::class);
        $groups->expects(self::once())->method('getById')->with(100)->willReturn(new QueryResult([$group]));
        $memberships = $this->createMock(UserToUserGroupService::class);
        $memberships->expects(self::once())->method('getUsersByGroupId')->with(100)->willReturn([21]);
        $users = self::createConfiguredStub(UserService::class, [
            'getAll' => [
                new User(['id' => 21, 'name' => 'Synthetic member', 'login' => 'member']),
                new User(['id' => 22, 'name' => 'Synthetic nonmember', 'login' => 'nonmember']),
            ],
        ]);

        $json = $this->dispatchGroupEdit(100, true, true, true, [
            UserGroupRepository::class => $groups,
            UserToUserGroupService::class => $memberships,
            UserService::class => $users,
        ]);

        self::assertIsString($json['data']['html'] ?? null);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $json['data']['html']]], $json);
        $form = (new Crawler($json['data']['html']))->filterXPath(
            '//div[@id="box-popup"]//form[@id="frmGroups"][@method="post"]'
        );
        self::assertCount(1, $form);
        self::assertSame('userGroup/saveEdit/100', $form->attr('data-action-route'));
        self::assertSame('appMgmt/save', $form->attr('data-onsubmit'));
        self::assertSame('Synthetic group', $form->filterXPath('.//input[@name="name"]')->attr('value'));
        self::assertSame('Fixture description', $form->filterXPath('.//input[@name="description"]')->attr('value'));
        $options = './/select[@name="users[]"][@multiple][not(@disabled)]/option';
        self::assertCount(1, $form->filterXPath($options . '[@value="22"][not(@selected)]'));
        self::assertSame(['21'], $form->filterXPath($options . '[@selected]')->extract(['value']));
    }

    public static function editDenialCases(): iterable
    {
        $sessionError = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        yield 'anonymous' => [false, false, false, $sessionError];
        yield 'authentication incomplete' => [true, false, true, $sessionError];
        yield 'group management denied' => [true, true, false, [
            'status' => 'ERROR',
            'description' => "You don't have permission to do this operation",
            'data' => null,
        ]];
    }

    #[Test]
    #[DataProvider('editDenialCases')]
    public function editRequiresCompletedSessionAndGroupPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageGroups,
        array $expected
    ): void {
        $groups = $this->createMock(UserGroupRepository::class);
        $groups->expects(self::never())->method('getById');

        self::assertSame($expected, $this->dispatchGroupEdit(100, $loggedIn, $authCompleted, $manageGroups, [
            UserGroupRepository::class => $groups,
        ]));
    }

    #[Test]
    public function editRejectsMissingGroup(): void
    {
        $groups = $this->createMock(UserGroupRepository::class);
        $groups->expects(self::once())->method('getById')->with(404)->willReturn(new QueryResult([]));

        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Group not found', 'data' => null],
            $this->dispatchGroupEdit(404, true, true, true, [UserGroupRepository::class => $groups])
        );
    }

    private function dispatchGroupEdit(
        int $id,
        bool $loggedIn,
        bool $authCompleted,
        bool $manageGroups,
        array $overrides
    ): array {
        $context = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => $loggedIn,
            'getAuthCompleted' => $authCompleted,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => new ProfileData(['mgmGroups' => $manageGroups]),
        ]);
        $response = new Response();
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'userGroup/edit/' . $id], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ]),
            $overrides + [
                Context::class => $context,
                SessionContext::class => $context,
                AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
                Response::class => $response,
            ]
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertSame(200, $response->code());

        return json_decode((string)$response->body(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSaveCreate')]
    public function saveCreate()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'userGroup/saveCreate'],
                $this->buildFormData()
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
    #[BodyChecker('outputCheckerSaveEdit')]
    public function saveEdit()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'userGroup/saveEdit/100'],
                $this->buildFormData()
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
        $generator = UserGroupGenerator::factory();

        $this->addDatabaseMapperResolver(
            UserGroup::class,
            QueryResult::withTotalNumRows(
                [
                    $generator->buildUserGroupData(),
                    $generator->buildUserGroupData()
                ],
                2
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userGroup/search', 'search' => 'test'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerForm')]
    public function view()
    {
        $this->addDatabaseMapperResolver(
            UserGroup::class,
            new QueryResult([UserGroupGenerator::factory()->buildUserGroupData()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'userGroup/view/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    private function buildFormData(): array
    {
        return [
            'name' => self::$faker->name(),
            'description' => self::$faker->text(),
            'users' => [],
        ];
    }

    private function outputCheckerForm(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        $crawler = new Crawler($json['data']['html']);
        $filter = $crawler->filterXPath('//div[@id="box-popup"]//form[@name="frmGroups"]//input[@name="name"]');

        self::assertCount(1, $filter);
    }

    private function outputCheckerDeleteMultiple(string $output): void
    {
        $this->assertSuccessDescription($output, 'Groups deleted');
    }

    private function outputCheckerDeleteSingle(string $output): void
    {
        $this->assertSuccessDescription($output, 'Group deleted');
    }

    private function outputCheckerSaveCreate(string $output): void
    {
        $this->assertSuccessDescription($output, 'Group added');
    }

    private function outputCheckerSaveEdit(string $output): void
    {
        $this->assertSuccessDescription($output, 'Group updated');
    }

    private function outputCheckerSearch(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertStringContainsString('tblGroups', $json['data']['html']);
    }

    private function assertSuccessDescription(string $output, string $description): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertSame($description, $json['description']);
    }

    /**
     * Accepts both the legacy integer status and the ActionResponse status name.
     */
    private function decodeSuccessfulResponse(string $output): array
    {
        $json = json_decode($output, true);

        self::assertIsArray($json, $output);
        self::assertTrue(in_array($json['status'] ?? null, [0, 'OK'], true), $output);

        return $json;
    }
}
